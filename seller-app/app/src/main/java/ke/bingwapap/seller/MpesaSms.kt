package ke.bingwapap.seller

/** Decides which messages leave the phone. Everything else in the inbox stays private. */
object MpesaSms {
    fun isWanted(sender: String?, text: String): Boolean =
        sender?.trim().equals("MPESA", ignoreCase = true) &&
            (text.contains("received from", ignoreCase = true) || Regex("""\brevers(ed|al)\b""", RegexOption.IGNORE_CASE).containsMatchIn(text))
}
