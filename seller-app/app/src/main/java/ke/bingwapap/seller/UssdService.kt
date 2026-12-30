package ke.bingwapap.seller

import android.accessibilityservice.AccessibilityService
import android.os.Bundle
import android.os.Handler
import android.os.Looper
import android.view.accessibility.AccessibilityEvent
import android.view.accessibility.AccessibilityNodeInfo

/** Reads and answers the phone's USSD windows, only while an order is being sent. */
class UssdService : AccessibilityService() {
    private class Job(val script: UssdScript, val done: (Move.Finish) -> Unit)

    private val main = Handler(Looper.getMainLooper())
    private var job: Job? = null
    private var answered: String? = null
    private val look = Runnable { look() }
    private val silence = Runnable { job?.let { finish(it.script.onSilence()) } }

    override fun onServiceConnected() {
        live = this
        // Android starts this service by itself after a restart or a crash, so it brings the selling back too.
        SellerService.kick(this)
    }
    override fun onInterrupt() = Unit
    override fun onDestroy() {
        live = null
        job?.let { finish(it.script.onSilence()) }
        super.onDestroy()
    }

    override fun onAccessibilityEvent(event: AccessibilityEvent?) {
        if (job == null) return
        main.removeCallbacks(look)
        main.postDelayed(look, 400)
    }

    /** Calls [done] exactly once, on the main thread. */
    fun start(script: UssdScript, dial: () -> Unit, done: (Move.Finish) -> Unit) = main.post {
        if (job != null) return@post done(Move.Finish("busy", "Another bundle is being sent."))
        // A window left open by something else must not be mistaken for ours.
        screen()?.let { press(it.root, cancel = true) }
        job = Job(script, done)
        answered = null
        waitFor(SCREEN_WAIT)
        try {
            dial()
        } catch (e: Exception) {
            finish(Move.Finish("failed", UssdScript.clip("Could not dial: ${e.message}")))
        }
    }

    private fun waitFor(ms: Long) {
        main.removeCallbacks(silence)
        main.postDelayed(silence, ms)
    }

    private class Screen(val root: AccessibilityNodeInfo, val text: String, val input: AccessibilityNodeInfo?)

    private fun look() {
        val job = job ?: return
        val screen = screen() ?: return
        if (screen.text == answered) return
        if (screen.text.isBlank() || (screen.input == null && RUNNING.containsMatchIn(screen.text))) return

        when (val move = job.script.onScreen(screen.text, screen.input != null)) {
            is Move.Finish -> finish(move, screen)
            is Move.Reply -> {
                answered = screen.text
                type(screen.input!!, move.text)
                // Sent only after a second look, because a touch or the keyboard can change what is in the box.
                main.postDelayed({ if (this.job === job) send(job, screen, move.text, 2) }, 250)
            }
        }
    }

    private fun type(input: AccessibilityNodeInfo, text: String) =
        input.performAction(AccessibilityNodeInfo.ACTION_SET_TEXT, Bundle().apply { putCharSequence(AccessibilityNodeInfo.ACTION_ARGUMENT_SET_TEXT_CHARSEQUENCE, text) })

    private fun send(job: Job, screen: Screen, text: String, tries: Int) {
        val input = screen.input!!
        when {
            // Somebody may have pressed Send by hand, so this must be checked, not sent again.
            !input.refresh() -> finish(Move.Finish("unknown", "The menu closed while it was being answered."))
            input.text?.toString()?.trim() == text ->
                if (press(screen.root, cancel = false)) waitFor(SCREEN_WAIT) else finish(Move.Finish("unknown", "The phone could not answer the menu."), screen)
            tries > 0 -> {
                type(input, text)
                main.postDelayed({ if (this.job === job) send(job, screen, text, tries - 1) }, 250)
            }
            // This answer was never sent, so nothing was sold.
            else -> finish(Move.Finish("busy", "The phone could not type the answer."), screen)
        }
    }

    /** Lets go of an order whose worker has stopped, so the next one does not find the menu taken. */
    fun drop() = main.post { finish(Move.Finish("unknown", "Stopped while sending.")) }

    private fun finish(move: Move.Finish, screen: Screen? = screen()) {
        val done = job?.done ?: return
        job = null
        main.removeCallbacks(look)
        main.removeCallbacks(silence)
        screen?.let { press(it.root, cancel = it.input != null) }
        done(move)
    }

    private fun screen(): Screen? {
        val root = (windows.mapNotNull { it.root } + listOfNotNull(rootInActiveWindow)).firstOrNull { isMenu(it) || isRunning(it) } ?: return null
        val texts = mutableListOf<String>()
        var input: AccessibilityNodeInfo? = null
        walk(root) {
            if (it.isEditable) input = it
            else if (!isButton(it)) it.text?.toString()?.takeIf(String::isNotBlank)?.let(texts::add)
        }
        return Screen(root, texts.joinToString("\n"), input)
    }

    private fun isMenu(root: AccessibilityNodeInfo): Boolean {
        if (root.packageName?.toString() !in PACKAGES || buttons(root).isEmpty()) return false
        // The practice menu shares a package with our own pages, so it must also be a message dialog.
        return root.packageName.toString() !in PracticeMenu.packages || root.findAccessibilityNodeInfosByViewId("android:id/message").isNotEmpty()
    }

    private fun isRunning(root: AccessibilityNodeInfo): Boolean {
        if (root.packageName?.toString() !in PACKAGES) return false
        var found = false
        walk(root) { if (RUNNING.containsMatchIn(it.text ?: "")) found = true }
        return found
    }

    private fun walk(node: AccessibilityNodeInfo, visit: (AccessibilityNodeInfo) -> Unit) {
        visit(node)
        for (i in 0 until node.childCount) node.getChild(i)?.let { walk(it, visit) }
    }

    private fun isButton(n: AccessibilityNodeInfo) = n.className?.toString() == "android.widget.Button"

    private fun buttons(root: AccessibilityNodeInfo) = buildList { walk(root) { if (isButton(it) && it.isEnabled) add(it) } }

    private fun press(root: AccessibilityNodeInfo, cancel: Boolean): Boolean {
        val all = buttons(root)
        val no = all.firstOrNull { CANCEL.matches(it.text?.trim() ?: "") }
        val target = if (cancel) no ?: all.singleOrNull() else all.lastOrNull { it != no }
        return target?.performAction(AccessibilityNodeInfo.ACTION_CLICK) ?: false
    }

    companion object {
        @Volatile var live: UssdService? = null
            private set
        private const val SCREEN_WAIT = 30_000L
        private val PACKAGES = setOf("com.android.phone") + PracticeMenu.packages
        private val RUNNING = Regex("""ussd code running|running ussd|please wait""", RegexOption.IGNORE_CASE)
        private val CANCEL = Regex("""cancel|dismiss|ghairi""", RegexOption.IGNORE_CASE)
    }
}
