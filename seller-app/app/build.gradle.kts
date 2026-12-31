plugins {
    id("com.android.application")
    id("org.jetbrains.kotlin.android")
}

android {
    namespace = "ke.bingwapap.seller"
    compileSdk = 36
    defaultConfig {
        applicationId = "ke.bingwapap.seller"
        minSdk = 24
        targetSdk = 36
        versionCode = 15
        versionName = "1.1"
        // Filled in by MAKE-REAL-APP, so agents do not have to type the address.
        buildConfigField("String", "SERVER", "\"${System.getenv("PAP_SITE") ?: "https://"}\"")
    }
    // The key and its password never live in this project.
    val keyFile: String? = System.getenv("PAP_KEY_FILE")
    signingConfigs {
        if (keyFile != null) create("real") { storeFile = file(keyFile); storePassword = System.getenv("PAP_KEY_PASS"); keyAlias = "papseller"; keyPassword = System.getenv("PAP_KEY_PASS") }
    }
    buildTypes {
        // The practice menu and plain http exist only in this build.
        debug { applicationIdSuffix = ".practice"; versionNameSuffix = "-practice" }
        release { signingConfig = signingConfigs.findByName("real"); isMinifyEnabled = true; proguardFiles(getDefaultProguardFile("proguard-android-optimize.txt")) }
    }
    compileOptions { sourceCompatibility = JavaVersion.VERSION_17; targetCompatibility = JavaVersion.VERSION_17 }
    kotlinOptions { jvmTarget = "17" }
    buildFeatures { buildConfig = true }
}

dependencies { testImplementation("junit:junit:4.13.2") }
