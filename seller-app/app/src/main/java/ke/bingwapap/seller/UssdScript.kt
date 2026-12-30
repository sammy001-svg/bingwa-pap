package ke.bingwapap.seller

/** What to do with the USSD screen that is showing now. */
sealed interface Move {
    data class Reply(val text: String) : Move
    data class Finish(val result: String, val reason: String?) : Move
}

/**
 * Walks one order through the menu. Pure logic, so it can be tested without a phone.
 *
 * A step is a label shown on the screen, `{phone}` for the customer's number, or `=2` to type exactly "2".
 * The golden rule: once the last step has been sent, only a clear answer counts. Anything else is "unknown",
 * because sending again could give the customer two bundles.
 */
class UssdScript(private val steps: List<String>, private val phone: String) {
    private var next = 0
    private var pages = 0
    private val sent = mutableListOf<String>()
    var replies = 0
        private set
    val committed get() = next >= steps.size

    fun onScreen(text: String, canReply: Boolean): Move = read(text, canReply).also { if (it is Move.Reply) sent += if (it.text == phone) "number" else it.text }

    private fun read(text: String, canReply: Boolean): Move {
        if (committed || !canReply) return outcome(text)

        val step = steps[next].trim()
        val options = options(text)
        val answer = when {
            step == PHONE -> if (options.size > 1) return changed("a phone number", text) else phone
            step.startsWith("=") -> step.drop(1).trim()
            else -> {
                val hits = match(step, options)
                if (hits.size > 1) return changed("only one \"$step\"", text)
                hits.firstOrNull() ?: run {
                    val more = options.filter { it.second.lowercase() in MORE }.map { it.first }
                    if (more.size != 1 || ++pages > 6) return changed("\"$step\"", text)
                    replies++
                    return Move.Reply(more[0])
                }
            }
        }
        next++
        pages = 0
        replies++
        return Move.Reply(answer)
    }

    /** Nothing more appeared on the screen. */
    fun onSilence() = if (replies == 0) Move.Finish("busy", "The menu did not open.") else Move.Finish("unknown", "The menu stopped answering.")

    private fun changed(wanted: String, text: String) = Move.Finish("failed", clip("The menu looks different: expected $wanted. Screen: $text"))

    private fun outcome(text: String): Move.Finish {
        // The answers so far show where a menu went wrong.
        val said = clip("Safaricom said: ${text.take(130)} [${sent.joinToString()}]")
        return when {
            // A wrong answer before the last step sold nothing, so it can be tried again.
            !committed && WRONG.containsMatchIn(text) -> Move.Finish("busy", said)
            REFUSED.containsMatchIn(text) -> Move.Finish("failed", said)
            SENT.containsMatchIn(text) -> Move.Finish("delivered", null)
            // Losing the line after the last step says nothing about whether the bundle went out.
            BUSY.containsMatchIn(text) && !committed -> Move.Finish("busy", said)
            else -> Move.Finish("unknown", said)
        }
    }

    companion object {
        const val PHONE = "{phone}"
        private val MORE = setOf("more", "next")
        // Safaricom writes "1:1GB". After a dot or dash a digit means a size such as 1.25GB, not an option.
        private val OPTION = Regex("""^\s*(\d{1,2})(?:[:)]\s*|[.\-]\s*(?!\d)|[.:)\-]?\s+)(.+?)\s*$""")
        private val WRONG = Regex("""invalid (input|choice|option|entry|selection)""", RegexOption.IGNORE_CASE)
        private val REFUSED = Regex("""unsuccessful|not successful|insufficient|not enough|not allowed|not eligible|not qualif|already|failed|declined|rejected|invalid (number|input|choice|option|entry)""", RegexOption.IGNORE_CASE)
        private val SENT = Regex("""\bsuccessful(ly)?\b|\byou have (sold|bought|purchased)\b""", RegexOption.IGNORE_CASE)
        private val BUSY = Regex("""connection problem|invalid mmi|try again|system (is )?busy|temporarily|time[d]? ?out|network""", RegexOption.IGNORE_CASE)

        fun options(text: String): List<Pair<String, String>> =
            text.lines().mapNotNull { OPTION.find(it)?.let { m -> m.groupValues[1] to m.groupValues[2] } }

        /** An exact label wins; otherwise the words must appear together, as whole words. */
        fun match(step: String, options: List<Pair<String, String>>): List<String> {
            val want = plain(step)
            val exact = options.filter { plain(it.second) == want }
            return exact.ifEmpty { options.filter { " ${plain(it.second)} ".contains(" $want ") } }.map { it.first }
        }

        private fun plain(s: String) = s.lowercase().replace(Regex("""(?<!\d)\.|\.(?!\d)|[^a-z0-9.]+"""), " ").replace(Regex(" +"), " ").trim()

        fun clip(s: String) = s.replace(Regex("\\s+"), " ").trim().take(200)
    }
}
