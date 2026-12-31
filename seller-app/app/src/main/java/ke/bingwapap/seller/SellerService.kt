package ke.bingwapap.seller

import android.annotation.SuppressLint
import android.app.Notification
import android.app.NotificationChannel
import android.app.NotificationManager
import android.app.PendingIntent
import android.app.Service
import android.content.Context
import android.content.Intent
import android.content.pm.ServiceInfo
import android.net.Uri
import android.os.Build
import android.os.Bundle
import android.os.PowerManager
import android.os.SystemClock
import android.telecom.TelecomManager
import org.json.JSONObject
import java.io.IOException
import java.util.concurrent.LinkedBlockingQueue
import java.util.concurrent.Semaphore
import java.util.concurrent.TimeUnit

/** What the first page of the app shows in one word. */
enum class Mood { STARTING, SELLING, SENDING, PAUSED, TOKENS, OFFLINE, PROBLEM }

/** The loop: pass on payments, take one order, send it, report it. One order at a time, always. */
class SellerService : Service() {
    private val store by lazy { Store.get(this) }
    private val api by lazy { Api(store) }
    private val bell = Semaphore(0)
    private var worker: Thread? = null
    private lateinit var wake: PowerManager.WakeLock

    /** Seconds until the next question, as the website asked for. Zero when it did not say. */
    private var asked = 0

    override fun onBind(intent: Intent?) = null

    override fun onCreate() {
        super.onCreate()
        wake = getSystemService(PowerManager::class.java).newWakeLock(PowerManager.PARTIAL_WAKE_LOCK, "papseller:work").apply { setReferenceCounted(false) }
    }

    override fun onStartCommand(intent: Intent?, flags: Int, startId: Int): Int {
        val going = worker?.isAlive == true
        try {
            if (going) show(status, mood) else show("Starting", Mood.STARTING)
        } catch (e: IllegalStateException) {
            // Android 12 and newer can refuse this while battery use is restricted. The next check, payment or restart tries again.
            store.note(REFUSED)
            stopSelf()
            return START_NOT_STICKY
        }
        if (!store.running || store.token == null) {
            stopSelf()
            return START_NOT_STICKY
        }
        KeepAlive.next(this)
        wake.acquire(AWAKE)
        beat = SystemClock.elapsedRealtime()
        if (going) bell.release() else worker = Thread(::work, "seller").apply { start() }
        return START_STICKY
    }

    /** Some phones end an app that is swiped off the recent list. */
    override fun onTaskRemoved(root: Intent?) = KeepAlive.next(this, 3_000)

    override fun onDestroy() {
        worker?.interrupt()
        worker = null
        if (wake.isHeld) wake.release()
        status = "Stopped"
        mood = Mood.STARTING
        beat = 0
        super.onDestroy()
    }

    private fun work() {
        var looked = 0L
        var errors = 0
        var warned: Trouble? = null
        var told = 0L
        var busyUntil = System.currentTimeMillis() + 600_000
        try {
            while (!Thread.currentThread().isInterrupted && store.running) {
                var pause: Long
                // The screen may be off for hours. Without this the processor sleeps, and orders wait until somebody touches the phone.
                wake.acquire(AWAKE)
                beat = SystemClock.elapsedRealtime()
                try {
                    // Whatever was being dialled when the app died: we cannot know, so we say so.
                    store.current?.let { settle(it, Move.Finish("unknown", "The app restarted while sending.")) }
                    // Some phones drop the "new message" signal to save battery, so the inbox is read again now and then.
                    if (System.currentTimeMillis() - looked > 60_000) {
                        Inbox.catchUp(this, if (looked == 0L) 24 else 1)
                        looked = System.currentTimeMillis()
                    }
                    flush()
                    val problem = Health.blocking(this)
                    if (problem != null) {
                        show(problem.text, Mood.PROBLEM)
                        val news = problem != warned
                        warned = problem
                        if (news) alert(problem.text)
                        // Otherwise the website only sees a silent phone, and cannot tell the agent why.
                        if (news || SystemClock.elapsedRealtime() - told > 60_000) {
                            say(problem.code)
                            told = SystemClock.elapsedRealtime()
                        }
                        pause = 15_000
                    } else {
                        warned = null
                        val worked = takeOne()
                        if (worked) busyUntil = System.currentTimeMillis() + 600_000
                        pause = if (worked) 1_500 else Pace.next(asked, System.currentTimeMillis() < busyUntil, Math.random())
                    }
                    lastContact = System.currentTimeMillis()
                    errors = 0
                } catch (e: IOException) {
                    show("No connection. Payments are saved and will be sent.", Mood.OFFLINE)
                    pause = Pace.afterError(errors++, Math.random())
                } catch (e: Api.Refused) {
                    if (e.code == 401) {
                        store.log("This phone was removed from the shop.")
                        store.unpair()
                        break
                    }
                    show(e.message ?: "The server refused the request.", Mood.PROBLEM)
                    pause = 30_000
                } catch (e: InterruptedException) {
                    throw e
                } catch (e: Exception) {
                    // One strange answer must not end the selling for the night.
                    runCatching {
                        store.note("The app had a problem and carried on")
                        show("Trying again", Mood.STARTING)
                    }
                    pause = 15_000
                }
                if (bell.tryAcquire(pause, TimeUnit.MILLISECONDS)) {
                    bell.drainPermits()
                    busyUntil = System.currentTimeMillis() + 600_000
                }
            }
        } catch (e: InterruptedException) {
            return
        }
        // An interrupted worker belongs to a stopped service; a new one may already be running.
        if (!Thread.currentThread().isInterrupted) stopSelf()
    }

    private fun say(state: String) = try {
        api.post("state", JSONObject().put("state", state).toString())
    } catch (e: Api.Refused) {
        if (e.code == 401) throw e
        null
    }

    private fun flush() {
        while (true) {
            val item = store.firstUnsent() ?: return
            try {
                val reply = api.post(item.path, item.body)
                store.sent(item.id)
                if (item.path == "messages") {
                    if (reply.optString("outcome") == "created") store.count("payments")
                    when (reply.optString("outcome")) {
                        "created" -> if (reply.optString("status") == "queued") store.log("Payment received") else {
                            store.log("Payment needs you. Open the portal.")
                            alert("A payment needs you. Open the portal, under Orders.")
                        }
                        "reversed" -> store.log("A payment was reversed")
                    }
                } else {
                    when (reply.optString("status")) {
                        "failed", "check" -> alert("An order needs you. Open the portal, under Orders.")
                        "queued" -> if (item.body.contains(Regex("insufficient|not enough", RegexOption.IGNORE_CASE))) alert("Your Bingwa line needs airtime. Top it up, then switch selling on.")
                    }
                    reply.optJSONObject("receipt_sms")?.let(::sendReceipt)
                }
            } catch (e: Api.Refused) {
                if (e.code == 401) throw e
                store.sent(item.id)
                store.log("Not accepted: ${e.message}")
            }
        }
    }

    private fun takeOne(): Boolean {
        val reply = api.post("orders/next", "{}")
        asked = reply.optInt("wait", 0)
        newer(reply.optInt("app", 0))
        val order = reply.optJSONObject("order")
        if (order == null) {
            when {
                !reply.isNull("notice") -> show(reply.getString("notice"), Mood.TOKENS)
                reply.optBoolean("selling") -> show("Selling. Waiting for payments.", Mood.SELLING)
                else -> show("Paused in the agent portal.", Mood.PAUSED)
            }
            return false
        }
        if (!order.getBoolean("dial")) {
            settle(order, Move.Finish("unknown", "The phone lost this order before reporting it."))
            return true
        }

        store.current = order
        show("Sending ${order.getString("bundle")}", Mood.SENDING)
        settle(order, dial(order))
        flush()
        return true
    }

    /** The website offers a newer app. Said once for each version; the first page of the app keeps showing it. */
    private fun newer(version: Int) {
        if (version == store.newest) return
        store.newest = version
        if (version > BuildConfig.VERSION_CODE) alert("A new version of Pap Seller is ready. Open the app to get it.")
    }

    private fun settle(order: JSONObject, end: Move.Finish) {
        store.addResult(order.getLong("id"), order.getInt("attempt"), end.result, end.reason)
        store.current = null
        if (end.result != "busy") store.count(if (end.result == "delivered") "delivered" else "problems")
        val name = order.getString("bundle")
        store.log(when (end.result) {
            "delivered" -> "Delivered $name"
            "busy" -> "Network busy, $name will be tried again"
            "failed" -> "Failed $name. ${end.reason ?: ""}"
            else -> "Check $name before sending again"
        })
    }

    private fun dial(order: JSONObject): Move.Finish {
        val service = UssdService.live ?: return Move.Finish("busy", "The menu helper is switched off.")
        val list = order.getJSONArray("menu_steps")
        val phone = "0" + order.getString("recipient").removePrefix("254")
        val answer = LinkedBlockingQueue<Move.Finish>()
        val code = order.getString("ussd_code")

        @Suppress("DEPRECATION")
        val light = getSystemService(PowerManager::class.java).newWakeLock(PowerManager.SCREEN_BRIGHT_WAKE_LOCK or PowerManager.ACQUIRE_CAUSES_WAKEUP, "papseller:screen")
        light.acquire(200_000)
        try {
            WakeActivity.open(service)
            service.start(UssdScript(List(list.length(), list::getString), phone), { if (!PracticeMenu.open(service, store)) call(code) }, answer::offer)
            // Shorter than the server's five-minute limit, longer than any normal menu.
            return answer.poll(200, TimeUnit.SECONDS) ?: Move.Finish("unknown", "The menu took too long.").also { service.drop() }
        } catch (e: InterruptedException) {
            service.drop()
            throw e
        } finally {
            light.release()
        }
    }

    @SuppressLint("MissingPermission")
    private fun call(code: String) {
        val extras = Bundle()
        Sims.chosen(this, store)?.let { extras.putParcelable(TelecomManager.EXTRA_PHONE_ACCOUNT_HANDLE, it) }
        getSystemService(TelecomManager::class.java).placeCall(Uri.fromParts("tel", code, null), extras)
    }

    private fun sendReceipt(sms: JSONObject) = try {
        if (PracticeMenu.keepsReceipts) store.log("Practice receipt, not sent: ${sms.getString("text")}") else textCustomer(sms)
    } catch (e: Exception) {
        store.log("The SMS receipt could not be sent")
    }

    private fun textCustomer(sms: JSONObject) {
        val manager = Sims.smsManager(this, store)
        manager.sendMultipartTextMessage("+" + sms.getString("to"), null, manager.divideMessage(sms.getString("text")), null, null)
    }

    /** Makes a sound, unlike the quiet "Selling" note, because a customer is waiting. */
    private fun alert(text: String) {
        val manager = getSystemService(NotificationManager::class.java)
        if (Build.VERSION.SDK_INT >= 26) manager.createNotificationChannel(NotificationChannel("attention", "Needs you", NotificationManager.IMPORTANCE_HIGH))
        val open = PendingIntent.getActivity(this, 0, Intent(this, MainActivity::class.java), PendingIntent.FLAG_IMMUTABLE)
        @Suppress("DEPRECATION")
        val note = (if (Build.VERSION.SDK_INT >= 26) Notification.Builder(this, "attention") else Notification.Builder(this).setDefaults(Notification.DEFAULT_ALL))
            .setSmallIcon(R.drawable.ic_note).setContentTitle(store.shop.ifEmpty { "Pap Seller" }).setContentText(text).setStyle(Notification.BigTextStyle().bigText(text)).setContentIntent(open).setAutoCancel(true).build()
        manager.notify(2, note)
    }

    private fun show(text: String, now: Mood) {
        status = text
        mood = now
        val manager = getSystemService(NotificationManager::class.java)
        if (Build.VERSION.SDK_INT >= 26) manager.createNotificationChannel(NotificationChannel("selling", "Selling", NotificationManager.IMPORTANCE_LOW))
        val open = PendingIntent.getActivity(this, 0, Intent(this, MainActivity::class.java), PendingIntent.FLAG_IMMUTABLE)
        @Suppress("DEPRECATION")
        val note = (if (Build.VERSION.SDK_INT >= 26) Notification.Builder(this, "selling") else Notification.Builder(this))
            .setSmallIcon(R.drawable.ic_note).setContentTitle(store.shop.ifEmpty { "Pap Seller" }).setContentText(text).setContentIntent(open).setOngoing(true).build()
        if (Build.VERSION.SDK_INT >= 34) startForeground(1, note, ServiceInfo.FOREGROUND_SERVICE_TYPE_SPECIAL_USE) else startForeground(1, note)
    }

    companion object {
        @Volatile var status = "Stopped"
        @Volatile var mood = Mood.STARTING
        @Volatile var lastContact = 0L

        /** When the loop last went round, in time since the phone started. Zero while nothing is running. */
        @Volatile var beat = 0L

        /** Longer than one turn of the loop can take, even with a slow menu and no internet. */
        private const val AWAKE = 600_000L
        private const val REFUSED = "Android stopped the app from starting. Set battery to Unrestricted."

        fun kick(context: Context) {
            val store = Store.get(context)
            if (!store.running || store.token == null) return
            val intent = Intent(context, SellerService::class.java)
            try {
                if (Build.VERSION.SDK_INT >= 26) context.startForegroundService(intent) else context.startService(intent)
            } catch (e: IllegalStateException) {
                store.note(REFUSED)
            }
        }
    }
}
