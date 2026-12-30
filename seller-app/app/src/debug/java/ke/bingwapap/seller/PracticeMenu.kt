package ke.bingwapap.seller

import android.app.Activity
import android.app.AlertDialog
import android.content.Context
import android.content.Intent
import android.os.Bundle
import android.os.Handler
import android.os.Looper
import android.widget.EditText

/** Stands in for *180# in the practice build, which therefore never dials Safaricom. */
object PracticeMenu {
    val packages = setOf(BuildConfig.APPLICATION_ID)
    const val defaultServer = "http://"

    /** Practice numbers may belong to real people, so nothing is ever texted. */
    const val keepsReceipts = true

    fun open(context: Context, store: Store): Boolean {
        context.startActivity(Intent(context, PracticeActivity::class.java).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_CLEAR_TASK))
        return true
    }

    /** The emulator can only send SMS from a number, so this one plays M-Pesa. */
    fun sender(sender: String?) = if (sender?.endsWith("67372") == true) "MPESA" else sender
}

/** An invented menu, not Safaricom's. The last digit of the number decides the ending. */
class PracticeActivity : Activity() {
    override fun onCreate(state: Bundle?) {
        super.onCreate(state)
        ask("Practice menu\n1. My account\n2. Sell data\n3. Sell minutes\n4. Sell SMS") {
            when (it) { "2" -> bundles(); "3" -> pick("1. 45 minutes 3 hours\n2. 50 minutes until midnight"); "4" -> pick("1. 20 SMS 24 hours\n2. 200 SMS 24 hours\n3. 1000 SMS 7 days"); else -> end("Invalid choice") }
        }
    }

    private fun bundles() = ask("Choose\n1. 250MB 24 hours\n2. 1.25GB until midnight\n98. More") {
        when (it) { "98" -> ask("Choose\n3. 1GB 1 hour\n4. 350MB 7 days") { number() }; "1", "2" -> number(); else -> end("Invalid choice") }
    }

    private fun pick(list: String) = ask("Choose\n$list") { if (it in list.lines().map { l -> l.substringBefore(".") }) number() else end("Invalid choice") }

    private fun number() = ask("Enter the customer's phone number") { phone ->
        ask("Sell to $phone?\n1. Confirm\n2. Stop") {
            end(when { it != "1" -> "Request declined"; phone.endsWith("8") -> "Insufficient airtime balance"; phone.endsWith("9") -> "Connection problem or invalid MMI code."; else -> "Bundle sold successfully to $phone" })
        }
    }

    private fun ask(text: String, then: (String) -> Unit) {
        val input = EditText(this)
        AlertDialog.Builder(this).setMessage(text).setView(input).setCancelable(false).setNegativeButton("Cancel") { _, _ -> finish() }
            .setPositiveButton("Send") { _, _ -> Handler(Looper.getMainLooper()).postDelayed({ if (!isFinishing) then(input.text.toString()) }, 700) }.show()
    }

    private fun end(text: String) {
        AlertDialog.Builder(this).setMessage(text).setCancelable(false).setPositiveButton("OK") { _, _ -> finish() }.show()
    }
}
