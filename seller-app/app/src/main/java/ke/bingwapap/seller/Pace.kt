package ke.bingwapap.seller

/** How long to wait before asking the website again, in milliseconds. [luck] is between 0 and 1, so thousands of phones never ask in the same moment. */
object Pace {
    /** The website knows how busy it is and what this shop is waiting for. An M-Pesa message ends the wait at once. */
    fun next(asked: Int, busy: Boolean, luck: Double): Long {
        val wait = if (asked > 0) asked.coerceIn(2, 120) * 1_000L else if (busy) 5_000L else 20_000L
        return (wait * (0.9 + 0.2 * luck)).toLong()
    }

    /** Longer after each error, up to about a minute. When the website comes back, the phones do not all arrive together. */
    fun afterError(errors: Int, luck: Double): Long = (minOf(60_000L, 3_000L shl errors.coerceIn(0, 5)) * (0.6 + 0.8 * luck)).toLong()
}