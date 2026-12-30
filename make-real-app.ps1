# Builds the signed app that agents install, and puts it on the website's /app page.
$ErrorActionPreference = 'Stop'
$root = $PSScriptRoot
$jdk = "$env:LOCALAPPDATA\Programs\bingwa-tools\jdk-17.0.21.1+2"
$sdk = "$env:LOCALAPPDATA\Android\Sdk"
$gradle = Get-ChildItem "$env:USERPROFILE\.gradle\wrapper\dists\gradle-8.13-bin\*\gradle-8.13\bin\gradle.bat" -ErrorAction SilentlyContinue | Select-Object -First 1
$keyDir = if ($env:PAP_KEY_DIR) { $env:PAP_KEY_DIR } else { "$env:USERPROFILE\Documents\Bingwa Pap signing key" }
$key = Join-Path $keyDir 'papseller.jks'
$siteFile = Join-Path $keyDir 'website.txt'

function Read-Secret([string]$ask) {
    $s = Read-Host $ask -AsSecureString
    $p = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($s)
    try { [Runtime.InteropServices.Marshal]::PtrToStringBSTR($p) } finally { [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($p) }
}
function Stop-Here([string]$why) { Write-Host "`n$why" -ForegroundColor Red; exit 1 }

if (-not (Test-Path "$jdk\bin\keytool.exe") -or -not $gradle -or -not (Test-Path $sdk)) { Stop-Here 'The Android build tools are missing on this computer.' }

$site = $env:PAP_SITE
if (-not $site) {
    $old = if (Test-Path $siteFile) { (Get-Content $siteFile -Raw).Trim() } else { '' }
    $site = Read-Host $(if ($old) { "Website address (press Enter for $old)" } else { 'Website address, such as https://yourdomain' })
    if (-not $site) { $site = $old }
}
$site = $site.Trim().TrimEnd('/')
if ($site -notmatch '^https://[a-z0-9.-]+\.[a-z]{2,}$') { Stop-Here 'The address must look like https://yourdomain. Nothing was made.' }

$given = $env:PAP_KEY_PASS
try {
    if (Test-Path $key) {
        if (-not $given) { $env:PAP_KEY_PASS = Read-Secret 'Signing password' }
        $ErrorActionPreference = 'Continue'
        & "$jdk\bin\keytool.exe" -list -keystore $key -storepass:env PAP_KEY_PASS -alias papseller *> $null
        $ok = $LASTEXITCODE -eq 0
        $ErrorActionPreference = 'Stop'
        if (-not $ok) { Stop-Here 'That password does not open the signing key. Nothing was made.' }
    } else {
        Write-Host "`nThis makes your signing key. It proves that every update really comes from you."
        Write-Host 'If you lose the key or its password, agents must remove the app and start again to get updates.' -ForegroundColor Yellow
        if (-not $given) {
            $env:PAP_KEY_PASS = Read-Secret 'Choose a password of at least 12 letters and numbers (nothing shows)'
            if ((Read-Secret 'Type it again') -cne $env:PAP_KEY_PASS) { Stop-Here 'The passwords are different. Nothing was made.' }
        }
        if ($env:PAP_KEY_PASS -notmatch '^[\x21-\x7e]{12,}$') { Stop-Here 'Use at least 12 letters, numbers or signs, without spaces. Nothing was made.' }
        New-Item -ItemType Directory -Force $keyDir | Out-Null
        $ErrorActionPreference = 'Continue'
        & "$jdk\bin\keytool.exe" -genkeypair -keystore $key -storetype PKCS12 -storepass:env PAP_KEY_PASS -alias papseller -keyalg RSA -keysize 4096 -validity 12000 -dname 'CN=Bingwa Pap, C=KE' *> $null
        $ok = $LASTEXITCODE -eq 0
        $ErrorActionPreference = 'Stop'
        if (-not $ok) { Stop-Here 'The key could not be made.' }
    }
    Set-Content $siteFile $site -Encoding ascii

    # Built outside the project, so it stays small and clean.
    $work = "$env:LOCALAPPDATA\Programs\bingwa-tools\build-seller"
    robocopy "$root\seller-app" $work /MIR /XD build .gradle /NFL /NDL /NJH /NJS | Out-Null
    if ($LASTEXITCODE -ge 8) { Stop-Here 'The app files could not be copied.' }

    Write-Host "`nBuilding the app for $site. This takes a few minutes..."
    $env:JAVA_HOME = $jdk; $env:ANDROID_HOME = $sdk; $env:PAP_KEY_FILE = $key; $env:PAP_SITE = $site
    $log = "$work\build.log"
    $ErrorActionPreference = 'Continue'
    # --no-daemon: a background Gradle would keep the password in memory.
    & $gradle.FullName -p $work --no-daemon --console=plain testReleaseUnitTest assembleRelease *> $log
    $ok = $LASTEXITCODE -eq 0
    $ErrorActionPreference = 'Stop'
    $apk = "$work\app\build\outputs\apk\release\app-release.apk"
    if (-not $ok -or -not (Test-Path $apk)) { Stop-Here "The build failed. Details: $log" }

    $signer = Get-ChildItem "$sdk\build-tools\*\lib\apksigner.jar" | Sort-Object FullName | Select-Object -Last 1
    & "$jdk\bin\java.exe" -jar $signer.FullName verify $apk
    if ($LASTEXITCODE -ne 0) { Stop-Here 'The signature is not right, so the app was not published.' }

    $out = if ($env:PAP_OUT) { $env:PAP_OUT } else { "$root\platform\public\files" }
    Copy-Item $apk "$out\PapSeller.apk" -Force
} finally {
    if (-not $given) { Remove-Item Env:PAP_KEY_PASS -ErrorAction SilentlyContinue }
}

Write-Host "`nDone. The app is on the website's download page." -ForegroundColor Green
Write-Host '1. Upload platform\public\files\PapSeller.apk to public/files on your site, with File Manager in cPanel.'
Write-Host "2. Agents open $site/app on their selling phone."
Write-Host "3. Copy this folder to a safe place, such as a USB stick you keep locked away:`n   $keyDir"
Write-Host '   Write the password down and keep it somewhere else. Never send either to anyone.'
