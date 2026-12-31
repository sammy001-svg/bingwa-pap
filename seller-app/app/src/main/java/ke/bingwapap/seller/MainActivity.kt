package ke.bingwapap.seller

import android.annotation.SuppressLint
import android.app.Activity
import android.app.AlertDialog
import android.content.ActivityNotFoundException
import android.content.Intent
import android.graphics.Color
import android.graphics.drawable.GradientDrawable
import android.net.Uri
import android.os.Build
import android.os.Bundle
import android.os.Handler
import android.os.Looper
import android.provider.Settings
import android.text.InputType
import android.view.Gravity
import android.view.MotionEvent
import android.view.View
import android.view.ViewGroup
import android.widget.EditText
import android.widget.ImageView
import android.widget.LinearLayout
import android.widget.ScrollView
import android.widget.TextView
import android.widget.Toast
import org.json.JSONObject
import java.text.SimpleDateFormat
import java.util.Date
import java.util.Locale

/** Three pages: is this phone selling, what happened, and is the phone ready. */
class MainActivity : Activity() {
    private enum class Tab(val label: String, val icon: Int) { SELLING("Selling", R.drawable.i_bolt), ACTIVITY("Activity", R.drawable.i_list), PHONE("This phone", R.drawable.i_phone) }

    private class State(val word: String, val text: String, val color: Int, val icon: Int, val live: Boolean = false, val fast: Boolean = false, val help: Pair<String, String>? = null)

    private class Check(val icon: Int, val name: String, val why: String, val ok: Boolean, val fix: String, val go: () -> Unit)

    private val store by lazy { Store.get(this) }
    private val main = Handler(Looper.getMainLooper())
    private lateinit var look: Look
    private lateinit var head: LinearLayout
    private lateinit var scroll: ScrollView
    private lateinit var page: LinearLayout
    private lateinit var bar: LinearLayout
    private var tab = Tab.SELLING
    private var shown = ""
    private var touching = false
    private var below = 0

    /** A small screen or big letters: buttons go under the words instead of beside them. */
    private val tight get() = resources.configuration.run { screenWidthDp / fontScale < 340 }
    private val tick = object : Runnable {
        override fun run() {
            if (store.token != null) draw()
            main.postDelayed(this, 1500)
        }
    }

    // ---- Life of the page

    override fun onCreate(state: Bundle?) {
        look = Look(this, !store.light)
        setTheme(if (look.dark) R.style.App else R.style.AppLight)
        super.onCreate(state)
        tab = Tab.entries[state?.getInt("tab") ?: 0]
        head = LinearLayout(this).apply { gravity = Gravity.CENTER_VERTICAL }
        page = column().apply { clipChildren = false; clipToPadding = false }
        scroll = ScrollView(this).apply { addView(page); isVerticalScrollBarEnabled = false; clipToPadding = false }
        bar = LinearLayout(this).apply { setBackgroundColor(look.bar) }
        val root = column().apply {
            background = GradientDrawable(GradientDrawable.Orientation.TOP_BOTTOM, intArrayOf(look.backTop, look.back, look.back))
            addView(head, LinearLayout.LayoutParams(-1, -2))
            addView(scroll, LinearLayout.LayoutParams(-1, 0, 1f))
            addView(bar, LinearLayout.LayoutParams(-1, -2))
        }
        root.setOnApplyWindowInsetsListener { _, i ->
            @Suppress("DEPRECATION")
            root.setPadding(0, i.systemWindowInsetTop, 0, 0)
            @Suppress("DEPRECATION")
            below = i.systemWindowInsetBottom
            space()
            i
        }
        setContentView(root)
        if (!look.dark && Build.VERSION.SDK_INT >= 26) {
            window.navigationBarColor = look.bar
            @Suppress("DEPRECATION")
            root.systemUiVisibility = View.SYSTEM_UI_FLAG_LIGHT_STATUS_BAR or View.SYSTEM_UI_FLAG_LIGHT_NAVIGATION_BAR
        }
    }

    /** Keeps the last line clear of the phone's own buttons and the keyboard. */
    private fun space() {
        bar.setPadding(dp(8), dp(8), dp(8), dp(8) + below)
        // On a wide screen the page stays as narrow as a phone.
        val side = maxOf(dp(16), (resources.displayMetrics.widthPixels - dp(560)) / 2)
        head.setPadding(side, dp(12), side - dp(6), dp(8))
        page.setPadding(side, dp(6), side, dp(28) + if (store.token == null) below else 0)
    }

    override fun onSaveInstanceState(out: Bundle) {
        super.onSaveInstanceState(out)
        out.putInt("tab", tab.ordinal)
    }

    override fun onResume() {
        super.onResume()
        shown = ""
        draw()
        SellerService.kick(this)
        main.postDelayed(tick, 1500)
    }

    override fun onPause() {
        main.removeCallbacks(tick)
        super.onPause()
    }

    /** A page that is redrawn under a finger would lose the tap. */
    override fun dispatchTouchEvent(event: MotionEvent): Boolean {
        touching = event.actionMasked != MotionEvent.ACTION_UP && event.actionMasked != MotionEvent.ACTION_CANCEL
        return super.dispatchTouchEvent(event)
    }

    override fun onRequestPermissionsResult(code: Int, names: Array<String>, results: IntArray) {
        // Android stops asking after two refusals; then only the settings page can fix it.
        if (Health.missing(this).any { it != "android.permission.POST_NOTIFICATIONS" && !shouldShowRequestPermissionRationale(it) }) openAppSettings()
    }

    private fun draw() {
        val state = if (store.token == null) "pair" else listOf(tab, store.running, SellerService.status, SellerService.mood, Health.missing(this), UssdService.live != null, Health.batteryFree(this), Health.hasScreenLock(this), store.simId, Sims.all(this).size, store.unsentCount(), store.newest, COUNTS.map { store.today(it.first) }, store.recent(LONG)).toString()
        // Redraw only on change, so taps and scrolling are not disturbed.
        if (state == shown || touching) return
        shown = state
        head.removeAllViews()
        page.removeAllViews()
        bar.removeAllViews()
        bar.visibility = if (store.token == null) View.GONE else View.VISIBLE
        space()
        if (store.token == null) return pairing()
        header()
        when (tab) { Tab.SELLING -> selling(); Tab.ACTIVITY -> activity(); Tab.PHONE -> phone() }
        tabs()
    }

    private fun open(next: Tab) {
        if (tab == next) return scroll.smoothScrollTo(0, 0)
        tab = next
        redraw()
        scroll.scrollTo(0, 0)
        page.alpha = 0f
        page.animate().alpha(1f).duration = 180
    }

    private fun redraw() { shown = ""; draw() }

    // ---- Frame

    private fun header() {
        head.addView(mark(40))
        head.addView(column().apply {
            addView(words(store.shop, 20f, look.ink, look.title).apply { maxLines = 1; ellipsize = android.text.TextUtils.TruncateAt.END })
            addView(words(if (BuildConfig.DEBUG) "Practice app" else "Pap Seller", 13.5f, look.soft))
        }, LinearLayout.LayoutParams(0, -2, 1f).apply { marginStart = dp(12); marginEnd = dp(8) })
        head.addView(lamp())
    }

    private fun lamp() = tapIcon(if (look.dark) R.drawable.i_sun else R.drawable.i_moon, look.mango, if (look.dark) "Change to the light look" else "Change to the dark look") {
        store.light = look.dark
        recreate()
    }

    private fun tabs() {
        val problems = checks().count { !it.ok }
        Tab.entries.forEach { t ->
            val on = t == tab
            val badge = if (t == Tab.PHONE && problems > 0) problems else 0
            bar.addView(column().apply {
                gravity = Gravity.CENTER_HORIZONTAL
                addView(LinearLayout(context).apply {
                    gravity = Gravity.CENTER
                    if (on) background = look.chip(look.green)
                    addView(picture(t.icon, if (on) look.green else look.soft), LinearLayout.LayoutParams(dp(24), dp(24)))
                    if (badge > 0) addView(words("$badge", 12f, if (look.dark) Color.BLACK else Color.WHITE, look.strong).apply {
                        gravity = Gravity.CENTER
                        background = GradientDrawable().apply { cornerRadius = look.dp(10); setColor(look.coral) }
                    }, LinearLayout.LayoutParams(dp(20), dp(20)).apply { marginStart = dp(5) })
                }, LinearLayout.LayoutParams(dp(68), dp(34)))
                addView(words(t.label, 13f, if (on) look.green else look.soft, look.strong), LinearLayout.LayoutParams(-2, -2).apply { topMargin = dp(3) })
                isClickable = true
                isSelected = on
                contentDescription = t.label + if (badge > 0) ", $badge to fix" else ""
                setOnClickListener { open(t) }
            }, LinearLayout.LayoutParams(0, -2, 1f))
        }
    }

    // ---- Page 1: selling

    private fun state(): State {
        if (!store.running) return State("Not selling", "Start selling, then leave this phone on.", look.soft, R.drawable.i_power)
        val text = SellerService.status
        return when (SellerService.mood) {
            Mood.STARTING -> State("Starting", "Connecting to your shop.", look.cyan, R.drawable.i_refresh, live = true, fast = true)
            Mood.SELLING -> State("Selling", "Waiting for payments. You can close this app.", look.green, R.drawable.i_bolt, live = true)
            Mood.SENDING -> State("Sending", text.removePrefix("Sending "), look.cyan, R.drawable.i_send, live = true, fast = true)
            Mood.PAUSED -> State("Paused", "Selling is switched off in your portal.", look.mango, R.drawable.i_pause, help = "Open the portal" to "agent")
            Mood.TOKENS -> State("Out of tokens", text, look.mango, R.drawable.i_coin, help = "Buy tokens" to "agent/tokens")
            Mood.OFFLINE -> State("No internet", "Payments are saved on this phone and sent when it is back.", look.coral, R.drawable.i_offline)
            Mood.PROBLEM -> State("Needs you", text.removePrefix("Open the app and ").replaceFirstChar(Char::uppercase), look.coral, R.drawable.i_alert)
        }
    }

    private fun selling() {
        val now = state()
        page.addView(card(now.color.takeIf { store.running }) {
            gravity = Gravity.CENTER_HORIZONTAL
            setPadding(dp(20), dp(8), dp(20), dp(24))
            addView(Ring(context, look, now.color, now.icon, now.live, now.fast), LinearLayout.LayoutParams(dp(220), dp(220)))
            addView(words(now.word, 31f, look.ink, look.title).apply { gravity = Gravity.CENTER; if (Build.VERSION.SDK_INT >= 28) isAccessibilityHeading = true })
            addView(words(now.text, 16f, look.soft).apply { gravity = Gravity.CENTER }, below(6))
            now.help?.let { (label, path) -> addView(push(label, Push.MAIN) { portal(path) }, wide(20)) }
            if (store.running) addView(push("Stop this phone", Push.PLAIN) { stop() }, wide(if (now.help == null) 20 else 10))
            else addView(push("Start selling", Push.MAIN) { start() }, wide(20))
        }, wide(6))

        if (store.newest > BuildConfig.VERSION_CODE) page.addView(card(look.cyan) {
            addView(words("A new version of this app is ready. Install it over this one. Your shop stays connected.", 15.5f, look.ink))
            addView(push("Get the new version", Push.PLAIN) { portal("app") }, wide(12))
        }, wide(16))

        val broken = checks().filter { !it.ok }
        if (broken.isNotEmpty()) {
            heading(if (broken.size == 1) "1 thing to fix" else "${broken.size} things to fix", look.coral)
            page.addView(rows(broken.map(::checkRow)), wide(10))
        }

        page.addView(LinearLayout(this).apply {
            clipChildren = false
            COUNTS.forEachIndexed { i, (key, label) ->
                val color = listOf(look.cyan, look.green, look.coral)[i]
                addView(card(color) {
                    setPadding(dp(14), dp(16), dp(8), dp(16))
                    addView(words("${store.today(key)}", 28f, look.ink, look.title))
                    addView(words(label, 13.5f * minOf(1f, 1.1f / resources.configuration.fontScale), look.soft).apply { maxLines = 1 }, below(2))
                }, LinearLayout.LayoutParams(0, -2, 1f).apply { if (i > 0) marginStart = dp(10) })
            }
        }, wide(22))
        page.addView(words("Today on this phone", 13.5f, look.soft).apply { gravity = Gravity.CENTER }, wide(8))

        if (store.unsentCount() > 0) page.addView(card(look.mango) { addView(words("${store.unsentCount()} waiting for internet. They will be sent by themselves.", 15.5f, look.ink)) }, wide(16))

        val latest = store.recent(4)
        if (latest.isNotEmpty()) {
            heading("Latest", look.mango, "See all") { open(Tab.ACTIVITY) }
            page.addView(rows(latest.map(::lineRow)), wide(10))
        }
    }

    private fun start() { store.running = true; SellerService.kick(this); redraw() }

    private fun stop() = confirm("Stop selling on this phone?", "Customers can still pay. Their orders wait until you start again.", "Stop") {
        store.running = false
        sayStopped()
        redraw()
    }

    /** Ends the selling, and tells the website it was on purpose. Otherwise it texts the agent about a silent phone. */
    private fun sayStopped() {
        val token = store.token
        stopService(Intent(this, SellerService::class.java))
        Thread {
            try {
                // Anything the seller was still saying must arrive first.
                Thread.sleep(1_500)
                if (!store.running) Api(store).post("state", "{\"state\":\"stopped\"}", token)
            } catch (e: Exception) {
                // Without internet the agent gets one text, which is also true.
            }
        }.start()
    }

    // ---- Page 2: activity

    private fun activity() {
        val all = store.recent(LONG)
        val dayOf = SimpleDateFormat("EEEE d MMMM", Locale.ENGLISH)
        val today = dayOf.format(Date())
        val yesterday = dayOf.format(Date(System.currentTimeMillis() - 86_400_000L))
        if (all.isEmpty()) page.addView(card { gravity = Gravity.CENTER; setPadding(dp(20), dp(40), dp(20), dp(40))
            addView(tile(R.drawable.i_list, look.green, 56), LinearLayout.LayoutParams(dp(56), dp(56)))
            addView(words("Nothing yet", 20f, look.ink, look.title), below(14))
            addView(words("Payments and bundles show here as they happen.", 15.5f, look.soft).apply { gravity = Gravity.CENTER }, below(4))
        }, wide(10))
        all.groupBy { dayOf.format(Date(it.first)) }.entries.forEachIndexed { i, (day, lines) ->
            heading(when (day) { today -> "Today"; yesterday -> "Yesterday"; else -> day }, if (i == 0) look.green else look.cyan)
            page.addView(rows(lines.map(::lineRow)), wide(10))
        }
        page.addView(push("Open orders in the portal", Push.PLAIN) { portal("agent/orders") }, wide(22))
    }

    private fun lineRow(entry: Pair<Long, String>): View {
        val (at, line) = entry
        val (icon, color) = when (Kind.of(line)) {
            Kind.PAYMENT -> R.drawable.i_money to look.cyan
            Kind.DELIVERED -> R.drawable.i_check to look.green
            Kind.RETRY -> R.drawable.i_refresh to look.mango
            Kind.PROBLEM -> R.drawable.i_alert to look.coral
            Kind.NOTE -> R.drawable.i_note to look.soft
        }
        return row(icon, color, line.trim(), null, words(SimpleDateFormat("HH:mm", Locale.ENGLISH).format(Date(at)), 13.5f, look.soft))
    }

    // ---- Page 3: this phone

    private fun checks() = buildList {
        add(Check(R.drawable.i_chat, "SMS and phone access", "Reads payments and sends receipts", Health.missing(this@MainActivity).none { it != "android.permission.POST_NOTIFICATIONS" }, "Allow") { requestPermissions(Health.permissions.toTypedArray(), 1) })
        add(Check(R.drawable.i_keypad, "Menu helper", "Answers the *180# menu for you", UssdService.live != null, "Switch on") { explainHelper() })
        add(Check(R.drawable.i_battery, "Battery unrestricted", "So Android does not stop the app", Health.batteryFree(this@MainActivity), "Allow") { askBattery() })
        add(Check(R.drawable.i_unlock, "No screen lock", "A locked phone cannot send bundles", !Health.hasScreenLock(this@MainActivity), "Open") { startActivity(Intent(Settings.ACTION_SECURITY_SETTINGS)) })
        if (Sims.needsChoice(this@MainActivity, store)) add(Check(R.drawable.i_sim, "Bingwa line", "Choose the SIM that sells bundles", false, "Choose") { open(Tab.PHONE) })
    }

    private fun checkRow(check: Check): View {
        val color = if (check.ok) look.green else look.coral
        if (check.ok) return row(check.icon, color, check.name, check.why, picture(R.drawable.i_check, look.green).apply { layoutParams = LinearLayout.LayoutParams(dp(24), dp(24)); contentDescription = "Ready" })
        val fix = push(check.fix, Push.MAIN, small = true) { check.go() }
        if (!tight) return row(check.icon, color, check.name, check.why, fix)
        return column().apply {
            addView(row(check.icon, color, check.name, check.why, null))
            addView(fix, LinearLayout.LayoutParams(-1, -2).apply { marginStart = dp(16); marginEnd = dp(16); bottomMargin = dp(14) })
        }
    }

    private fun phone() {
        val all = checks()
        heading(if (all.all { it.ok }) "Ready to sell" else "Health check", if (all.all { it.ok }) look.green else look.coral)
        page.addView(rows(all.map(::checkRow)), wide(10))

        val sims = Sims.all(this)
        if (sims.size > 1) {
            heading("Line with Bingwa Sokoni", look.cyan)
            page.addView(rows(sims.map { (handle, label) ->
                val on = handle.id == store.simId
                row(R.drawable.i_sim, if (on) look.green else look.soft, label, if (on) "Sells the bundles" else "Tap to use this line", if (on) picture(R.drawable.i_check, look.green).apply { layoutParams = LinearLayout.LayoutParams(dp(24), dp(24)) } else null).apply {
                    setOnClickListener { store.simId = handle.id; redraw() }
                }
            }), wide(10))
        }

        heading("Shop", look.mango)
        page.addView(rows(listOf(
            row(R.drawable.i_link, look.cyan, "Agent portal", store.server.substringAfter("://"), null).apply { setOnClickListener { portal("agent") } },
            row(if (look.dark) R.drawable.i_moon else R.drawable.i_sun, look.mango, if (look.dark) "Dark look" else "Light look", "Tap to change", null).apply { setOnClickListener { store.light = look.dark; recreate() } },
            row(R.drawable.i_note, look.soft, "Version", BuildConfig.VERSION_NAME, null),
        )), wide(10))
        page.addView(push("Unpair from ${store.shop}", Push.DANGER) {
            confirm("Unpair this phone?", "It will stop selling. You need a new code from the portal to pair it again.", "Unpair") {
                sayStopped()
                store.unpair()
                tab = Tab.SELLING
                redraw()
            }
        }, wide(22))
    }

    // ---- Before pairing

    private fun pairing() {
        head.addView(View(this), LinearLayout.LayoutParams(0, 1, 1f))
        head.addView(lamp())
        page.addView(mark(84), LinearLayout.LayoutParams(dp(84), dp(84)).apply { gravity = Gravity.CENTER_HORIZONTAL; topMargin = dp(10) })
        page.addView(words("Pap Seller", 34f, look.ink, look.title).apply { gravity = Gravity.CENTER }, wide(16))
        page.addView(words("Connect this phone to your shop, and it sells bundles by itself.", 16.5f, look.soft).apply { gravity = Gravity.CENTER }, wide(6))

        page.addView(card(look.green) {
            setPadding(dp(20), dp(24), dp(20), dp(24))
            val site = field("Website address", store.server.ifEmpty { PracticeMenu.defaultServer }, InputType.TYPE_CLASS_TEXT or InputType.TYPE_TEXT_VARIATION_URI)
            val code = field("Pairing code", "", InputType.TYPE_CLASS_TEXT or InputType.TYPE_TEXT_FLAG_CAP_CHARACTERS or InputType.TYPE_TEXT_FLAG_NO_SUGGESTIONS).apply { hint = "ABCD-EFGH"; textSize = 24f; letterSpacing = .12f; typeface = look.title }
            val error = words("", 15.5f, look.coral, look.strong).apply { visibility = View.GONE; accessibilityLiveRegion = View.ACCESSIBILITY_LIVE_REGION_POLITE }
            addView(error, below(14))
            addView(push("Connect", Push.MAIN) { connect(it as PushButton, site.text.toString(), code.text.toString()) { problem -> error.text = problem; error.visibility = View.VISIBLE } }, wide(20))
        }, wide(24))

        heading("Where is my code?", look.mango)
        page.addView(rows(listOf("Use the phone with your Bingwa Sokoni line.", "Sign in to your agent portal and open Phones.", "Name this phone and get a pairing code.").mapIndexed { i, step ->
            LinearLayout(this).apply {
                gravity = Gravity.CENTER_VERTICAL
                setPadding(dp(16), dp(12), dp(16), dp(12))
                addView(words("${i + 1}", 18f, look.green, look.title).apply { gravity = Gravity.CENTER; background = look.chip(look.green) }, LinearLayout.LayoutParams(dp(40), dp(40)))
                addView(words(step, 16f, look.ink), LinearLayout.LayoutParams(0, -2, 1f).apply { marginStart = dp(14) })
            }
        }), wide(10))
    }

    private fun connect(go: PushButton, typed: String, code: String, fail: (String) -> Unit) {
        val url = typed.trim().trimEnd('/').let { if ("://" in it) it else "https://$it" }
        if (!url.startsWith("https://") && !BuildConfig.DEBUG) return fail("The address must start with https://")
        if (code.isBlank()) return fail("Type the pairing code from your portal.")
        go.isEnabled = false
        go.text = "Connecting"
        store.server = url
        Thread {
            val problem = try {
                val reply = Api(store).post("pair", JSONObject().put("code", code).toString(), null)
                store.shop = reply.getString("shop")
                store.pairedAt = System.currentTimeMillis()
                store.token = reply.getString("token")
                null
            } catch (e: Api.Refused) { e.message ?: "The code was refused." } catch (e: Exception) { "Could not reach the website. Check the address and your internet." }
            main.post { go.isEnabled = true; go.text = "Connect"; if (problem == null) redraw() else fail(problem) }
        }.start()
    }

    // ---- Android's own pages

    private fun explainHelper() = confirm("Switch on the menu helper", "Android calls this an accessibility service. It lets Pap Seller answer the *180# menu for you.\n\nIt reads only the phone's own USSD windows, and only while sending a bundle.\n\nIn the next screen choose Pap Seller and switch it on. If Android says the setting is restricted, open App info for Pap Seller, tap the three dots, then Allow restricted settings.") {
        startActivity(Intent(Settings.ACTION_ACCESSIBILITY_SETTINGS))
    }

    @SuppressLint("BatteryLife")
    private fun askBattery() = startActivity(Intent(Settings.ACTION_REQUEST_IGNORE_BATTERY_OPTIMIZATIONS, Uri.parse("package:$packageName")))

    private fun openAppSettings() = startActivity(Intent(Settings.ACTION_APPLICATION_DETAILS_SETTINGS, Uri.parse("package:$packageName")))

    private fun portal(path: String) = try {
        startActivity(Intent(Intent.ACTION_VIEW, Uri.parse("${store.server}/$path")))
    } catch (e: ActivityNotFoundException) {
        Toast.makeText(this, "This phone has no browser. Open ${store.server} on another one.", Toast.LENGTH_LONG).show()
    }

    private fun confirm(title: String, message: String, yes: String = "Continue", done: () -> Unit) {
        AlertDialog.Builder(this).setTitle(title).setMessage(message).setNegativeButton("Cancel", null).setPositiveButton(yes) { _, _ -> done() }.show()
    }

    // ---- Small parts

    private fun dp(n: Int) = look.dp(n).toInt()
    private fun wide(gap: Int) = LinearLayout.LayoutParams(-1, -2).apply { topMargin = dp(gap) }
    private fun below(gap: Int) = LinearLayout.LayoutParams(-2, -2).apply { topMargin = dp(gap) }
    private fun column() = LinearLayout(this).apply { orientation = LinearLayout.VERTICAL }

    private fun words(s: String, size: Float, color: Int, face: android.graphics.Typeface = look.plain) = TextView(this).apply {
        text = s
        textSize = size
        typeface = face
        setTextColor(color)
        includeFontPadding = false
        setLineSpacing(0f, 1.22f)
    }

    private fun picture(id: Int, color: Int) = ImageView(this).apply { setImageDrawable(look.icon(id, color)) }

    private fun tile(id: Int, color: Int, size: Int) = picture(id, color).apply { background = look.chip(color); val p = dp(size * 23 / 100); setPadding(p, p, p, p) }

    private fun mark(size: Int) = ImageView(this).apply { setImageDrawable(getDrawable(R.drawable.icon)); layoutParams = LinearLayout.LayoutParams(dp(size), dp(size)) }

    private fun tapIcon(id: Int, color: Int, name: String, tap: () -> Unit) = picture(id, color).apply {
        background = Panel(look, look.raise, look.card, look.edge, look.line, null, 14f, 3f)
        setPadding(dp(11), dp(11), dp(11), dp(14))
        contentDescription = name
        layoutParams = LinearLayout.LayoutParams(dp(46), dp(49))
        setOnClickListener { tap() }
    }

    private fun push(label: String, kind: Push, small: Boolean = false, tap: (View) -> Unit) = PushButton(this, look, label, kind, small).apply { setOnClickListener(tap) }

    private fun card(neon: Int? = null, fill: LinearLayout.() -> Unit) = column().apply {
        background = look.panel(neon)
        setPadding(dp(18), dp(16), dp(18), dp(20))
        fill()
    }

    private fun heading(text: String, color: Int, more: String? = null, tap: () -> Unit = {}) = page.addView(LinearLayout(this).apply {
        gravity = Gravity.CENTER_VERTICAL
        addView(View(context).apply { background = GradientDrawable().apply { cornerRadius = look.dp(3); setColor(color) } }, LinearLayout.LayoutParams(dp(5), dp(20)))
        addView(words(text, 20f, look.ink, look.title).apply { if (Build.VERSION.SDK_INT >= 28) isAccessibilityHeading = true }, LinearLayout.LayoutParams(0, -2, 1f).apply { marginStart = dp(11) })
        more?.let { addView(words(it, 15.5f, look.green, look.strong).apply { setPadding(dp(12), dp(12), dp(4), dp(12)); setOnClickListener { tap() } }) }
    }, wide(if (more == null) 28 else 18))

    /** Lines inside one card, with a thin rule between them. */
    private fun rows(all: List<View>) = card {
        setPadding(0, dp(4), 0, dp(8))
        all.forEachIndexed { i, view ->
            if (i > 0) addView(View(context).apply { setBackgroundColor(Look.clear(look.line, .7f)) }, LinearLayout.LayoutParams(-1, maxOf(1, dp(1))).apply { marginStart = dp(70); marginEnd = dp(16) })
            addView(view, ViewGroup.LayoutParams(-1, -2))
        }
    }

    private fun row(icon: Int, color: Int, name: String, note: String?, end: View?) = LinearLayout(this).apply {
        gravity = Gravity.CENTER_VERTICAL
        minimumHeight = dp(64)
        setPadding(dp(16), dp(11), dp(16), dp(11))
        addView(tile(icon, color, 42), LinearLayout.LayoutParams(dp(42), dp(42)))
        addView(column().apply {
            addView(words(name, 16f, look.ink, look.strong))
            note?.let { addView(words(it, 14f, look.soft), below(2)) }
        }, LinearLayout.LayoutParams(0, -2, 1f).apply { marginStart = dp(14); marginEnd = dp(10) })
        end?.let { addView(it) }
    }

    private fun LinearLayout.field(label: String, value: String, type: Int): EditText {
        addView(words(label, 15f, look.ink, look.strong), wide(if (childCount == 0) 0 else 18))
        return EditText(context).also {
            it.inputType = type
            it.setText(value)
            it.textSize = 18f
            it.typeface = look.plain
            it.contentDescription = label
            it.setTextColor(look.ink)
            it.setHintTextColor(Look.clear(look.soft, .55f))
            it.setPadding(dp(16), dp(14), dp(16), dp(14))
            val box = { on: Boolean -> GradientDrawable().apply { cornerRadius = look.dp(14); setColor(look.field); setStroke(dp(if (on) 2 else 1), if (on) look.green else look.line) } }
            it.background = box(false)
            it.setOnFocusChangeListener { v, on -> v.background = box(on) }
            addView(it, wide(7))
        }
    }

    private companion object {
        const val LONG = 60
        val COUNTS = listOf("payments" to "Payments", "delivered" to "Delivered", "problems" to "Problems")
    }
}
