package ke.bingwapap.seller

import android.content.Context

/** The real app has no practice mode. */
object PracticeMenu {
    val packages = emptySet<String>()
    const val defaultServer = BuildConfig.SERVER
    const val keepsReceipts = false
    fun open(context: Context, store: Store) = false
    fun sender(sender: String?) = sender
}
