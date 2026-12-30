package ke.bingwapap.seller

import android.Manifest
import android.annotation.SuppressLint
import android.app.KeyguardManager
import android.content.Context
import android.content.pm.PackageManager
import android.os.Build
import android.os.PowerManager
import android.telecom.PhoneAccountHandle
import android.telecom.TelecomManager
import android.telephony.SmsManager
import android.telephony.SubscriptionManager

object Health {
    val permissions = buildList {
        addAll(listOf(Manifest.permission.RECEIVE_SMS, Manifest.permission.READ_SMS, Manifest.permission.SEND_SMS, Manifest.permission.CALL_PHONE, Manifest.permission.READ_PHONE_STATE))
        if (Build.VERSION.SDK_INT >= 33) add(Manifest.permission.POST_NOTIFICATIONS)
    }

    fun missing(c: Context) = permissions.filter { c.checkSelfPermission(it) != PackageManager.PERMISSION_GRANTED }

    fun batteryFree(c: Context) = c.getSystemService(PowerManager::class.java).isIgnoringBatteryOptimizations(c.packageName)

    fun hasScreenLock(c: Context) = c.getSystemService(KeyguardManager::class.java).isDeviceSecure

    /** Anything here means an order would fail, so none is taken until it is fixed. */
    fun blocking(c: Context): Trouble? = when {
        missing(c).any { it != "android.permission.POST_NOTIFICATIONS" } -> Trouble.ACCESS
        UssdService.live == null -> Trouble.HELPER
        Sims.needsChoice(c, Store.get(c)) -> Trouble.LINE
        c.getSystemService(KeyguardManager::class.java).isDeviceLocked -> Trouble.LOCKED
        else -> null
    }
}

/** Why this phone cannot sell now. The website knows them by [code] and tells the agent. */
enum class Trouble(val code: String, val text: String) {
    ACCESS("access", "Open the app and allow SMS and phone access."),
    HELPER("helper", "Open the app and switch on the menu helper."),
    LINE("line", "Open the app and choose the Bingwa line."),
    LOCKED("locked", "The phone is locked. Remove its screen lock, so that it can sell on its own."),
}

@SuppressLint("MissingPermission")
object Sims {
    fun all(c: Context): List<Pair<PhoneAccountHandle, String>> = try {
        val telecom = c.getSystemService(TelecomManager::class.java)
        telecom.callCapablePhoneAccounts.map { it to (telecom.getPhoneAccount(it)?.label?.toString() ?: "SIM") }
    } catch (e: SecurityException) {
        emptyList()
    }

    fun chosen(c: Context, store: Store): PhoneAccountHandle? = all(c).let { sims -> sims.firstOrNull { it.first.id == store.simId }?.first ?: sims.singleOrNull()?.first }

    /** With two SIMs, guessing could sell from the wrong line. */
    fun needsChoice(c: Context, store: Store) = all(c).size > 1 && chosen(c, store) == null

    fun smsManager(c: Context, store: Store): SmsManager {
        val id = chosen(c, store)?.id
        val sub = try {
            c.getSystemService(SubscriptionManager::class.java).activeSubscriptionInfoList?.firstOrNull { it.subscriptionId.toString() == id || it.iccId.isNotEmpty() && it.iccId == id }?.subscriptionId
        } catch (e: SecurityException) {
            null
        }
        @Suppress("DEPRECATION")
        return if (sub != null) SmsManager.getSmsManagerForSubscriptionId(sub) else SmsManager.getDefault()
    }
}
