package ke.bingwapap.seller

import android.app.AlarmManager
import android.app.PendingIntent
import android.content.BroadcastReceiver
import android.content.Context
import android.content.Intent
import android.os.SystemClock
import android.provider.Telephony

class SmsReceiver : BroadcastReceiver() {
    override fun onReceive(context: Context, intent: Intent) {
        if (intent.action != Telephony.Sms.Intents.SMS_RECEIVED_ACTION) return
        val parts = Telephony.Sms.Intents.getMessagesFromIntent(intent) ?: return
        val store = Store.get(context)
        if (store.token == null) return
        // A long message arrives in several parts.
        parts.filterNotNull().groupBy { it.displayOriginatingAddress }.forEach { (sender, all) ->
            Inbox.take(store, sender, all.joinToString("") { it.displayMessageBody ?: "" })
        }
        SellerService.kick(context)
    }
}

class BootReceiver : BroadcastReceiver() {
    override fun onReceive(context: Context, intent: Intent) {
        if (intent.action in STARTS) KeepAlive.check(context)
    }

    // Some brands restart the phone in a quicker way, with a signal of their own.
    private companion object { val STARTS = setOf(Intent.ACTION_BOOT_COMPLETED, Intent.ACTION_MY_PACKAGE_REPLACED, "android.intent.action.QUICKBOOT_POWERON", "com.htc.intent.action.QUICKBOOT_POWERON") }
}

/** Looks every few minutes whether selling still runs, and starts it again if the phone ended it. Only while "Start selling" is on. */
class KeepAlive : BroadcastReceiver() {
    override fun onReceive(context: Context, intent: Intent) = check(context)

    companion object {
        const val EVERY = 600_000L

        fun check(context: Context) {
            val store = Store.get(context)
            if (!store.running || store.token == null) return
            next(context)
            if (stopped(SellerService.beat, SystemClock.elapsedRealtime())) SellerService.kick(context)
        }

        fun stopped(beat: Long, now: Long) = beat == 0L || now - beat > EVERY

        fun next(context: Context, after: Long = EVERY) {
            val due = PendingIntent.getBroadcast(context, 0, Intent(context, KeepAlive::class.java), PendingIntent.FLAG_IMMUTABLE or PendingIntent.FLAG_UPDATE_CURRENT)
            context.getSystemService(AlarmManager::class.java).setAndAllowWhileIdle(AlarmManager.ELAPSED_REALTIME_WAKEUP, SystemClock.elapsedRealtime() + after, due)
        }
    }
}

object Inbox {
    fun take(store: Store, sender: String?, text: String) {
        if (MpesaSms.isWanted(PracticeMenu.sender(sender), text)) store.addMessage(text)
    }

    /** Payments Android did not hand to us, for example while the phone or app was off. The server ignores any it already has. */
    fun catchUp(context: Context, hours: Int) {
        val since = maxOf(System.currentTimeMillis() - hours * 3_600_000L, Store.get(context).pairedAt).toString()
        try {
            context.contentResolver.query(Telephony.Sms.Inbox.CONTENT_URI, arrayOf("address", "body"), "date > ?", arrayOf(since), "date asc")?.use {
                while (it.moveToNext()) take(Store.get(context), it.getString(0), it.getString(1) ?: "")
            }
        } catch (e: SecurityException) {
            // The health check already asks for SMS access.
        }
    }
}
