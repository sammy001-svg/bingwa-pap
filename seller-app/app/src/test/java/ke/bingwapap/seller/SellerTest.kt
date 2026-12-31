package ke.bingwapap.seller

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

class SellerTest {
    private val steps = listOf("Sell data", "1GB 1 hour", "{phone}", "Confirm")
    private fun script() = UssdScript(steps, "0711222333")
    private fun UssdScript.reply(text: String) = (onScreen(text, true) as Move.Reply).text
    private fun UssdScript.end(text: String, canReply: Boolean = false) = (onScreen(text, canReply) as Move.Finish).result

    private fun committed() = script().apply {
        assertEquals("2", reply("Menu\n1. My account\n2. Sell data"))
        assertEquals("98", reply("Pick\n1. 1.25GB until midnight\n2. 1GB 24 hours\n98. More"))
        assertEquals("3", reply("Pick\n3. 1GB 1 hour @20\n4. 350MB 7 days"))
        assertEquals("0711222333", reply("Enter phone number"))
        assertFalse(committed)
        assertEquals("1", reply("Sell to 0711222333?\n1. Confirm\n2. Stop"))
        assertTrue(committed)
    }

    @Test fun fullSale() = assertEquals("delivered", committed().end("Bundle sold successfully"))

    @Test fun selling_is_started_again_only_when_it_has_really_stopped() {
        assertTrue(KeepAlive.stopped(0, 5_000))
        assertFalse(KeepAlive.stopped(1_000_000, 1_060_000))
        assertTrue(KeepAlive.stopped(1_000_000, 1_000_001 + KeepAlive.EVERY))
    }

    @Test fun theWebsiteSetsThePace() {
        assertEquals(30_000, Pace.next(30, true, 0.5))
        assertEquals(27_000, Pace.next(30, false, 0.0))
        assertEquals(33_000, Pace.next(30, false, 1.0))
        assertEquals(listOf(5_000L, 20_000L), listOf(true, false).map { Pace.next(0, it, 0.5) })
        // A strange answer can neither stop the selling nor make the phone ask without a break.
        assertEquals(listOf(5_000L, 2_000L, 120_000L), listOf(-7, 1, 999_999).map { Pace.next(it, true, 0.5) })
    }

    @Test fun errorsMakeItWaitLongerButNeverForever() {
        assertEquals(listOf(3_000L, 6_000L, 12_000L, 24_000L, 48_000L, 60_000L, 60_000L), (0..6).map { Pace.afterError(it, 0.5) })
        assertEquals(84_000, Pace.afterError(1_000_000, 1.0))
        assertTrue(Pace.afterError(0, 0.0) > 1_000)
    }

    @Test fun refusals() {
        listOf("Your request was unsuccessful", "Transaction was not successful", "Insufficient airtime balance", "Customer has already bought this offer today").forEach { assertEquals(it, "failed", committed().end(it)) }
    }

    @Test fun lostLineAfterTheLastStepIsNeverRetried() {
        listOf("Connection problem or invalid MMI code.", "System busy, try again later", "Your request is being processed", "").forEach { assertEquals(it, "unknown", committed().end(it)) }
        assertEquals("unknown", committed().end("Another question?\n1. Yes", canReply = true))
        assertEquals("unknown", committed().onSilence().result)
    }

    @Test fun lostLineBeforeTheLastStepIsSafeToRetry() {
        assertEquals("busy", script().end("Connection problem or invalid MMI code."))
        assertEquals("busy", script().onSilence().result)
        assertEquals("unknown", script().apply { reply("1. A\n2. Sell data") }.onSilence().result)
    }

    @Test fun neverPicksASimilarBundle() {
        val s = script().apply { reply("2. Sell data") }
        assertEquals("failed", s.end("1. 1.25GB 1 hour\n2. 1GB 24 hours\n3. 11GB 1 hour", true))
        val twice = script().apply { reply("2. Sell data") }
        assertEquals("failed", twice.end("1. 1GB 1 hour @20\n2. 1GB 1 hour @25", true))
    }

    @Test fun neverTypesThePhoneNumberIntoAMenu() {
        val s = script().apply { reply("2. Sell data"); reply("3. 1GB 1 hour") }
        assertEquals("failed", s.end("Pay with\n1. Airtime\n2. M-Pesa", true))
    }

    @Test fun stopsAfterTooManyPages() {
        val s = UssdScript(listOf("Missing"), "0711222333")
        repeat(6) { assertEquals("98", s.reply("page $it\n1. Other\n98. More")) }
        assertEquals("failed", s.end("page 7\n1. Other\n98. More", true))
    }

    /** The first two screens are copied from a real phone; the third is a guess in the same style. */
    @Test fun readsSafaricomsOwnStyle() {
        val s = UssdScript(listOf("Bingwa Sokoni", "Bingwa Ambassador", "1GB 1 hour"), "0711222333")
        assertEquals("5", s.reply("Welcome\n1:SIM Swap\n2:Subscriber Registration\n3:Get PUK Number\n4:Bonga Redemption\n5:Bingwa Sokoni\n6:Bamba Poa\n7:Lipa Mdogo Mdogo"))
        assertEquals("2", s.reply("Bingwa Sokoni Onboarding\nPlease select the appropriate option\n1:M-PESA Agent or Merchant\n2:Bingwa Ambassador"))
        assertEquals("3", s.reply("1:1.25GB till midnight\n2:1GB 24 hours\n3:1GB 1 hour @20"))
    }

    @Test fun findsMinutesAndSms() {
        val sms = UssdScript.options("Choose\n1:20 SMS\n2:200 SMS @10, 24hrs\n3:1000 SMS")
        assertEquals(listOf("1"), UssdScript.match("20 SMS", sms))
        assertEquals(listOf("2"), UssdScript.match("200 SMS", sms))
        assertEquals(listOf("3"), UssdScript.match("1000 SMS", sms))
        assertEquals(listOf("1"), UssdScript.match("45 mins", UssdScript.options("1. 45 Mins 3hrs\n2. 50 Mins midnight")))
    }

    @Test fun aWrongAnswerIsRetriedOnlyBeforeTheLastStep() {
        val s = script().apply { reply("2. Sell data") }
        val end = s.onScreen("Invalid choice", false) as Move.Finish
        assertEquals("busy", end.result)
        assertTrue(end.reason!!.endsWith("[2]"))
        assertEquals("failed", committed().end("Invalid choice"))
        val last = committed().onScreen("Connection problem", false) as Move.Finish
        assertTrue(last.reason!!.endsWith("[2, 98, 3, number, 1]"))
    }

    @Test fun literalStep() = assertEquals("2", UssdScript(listOf("=2"), "x").reply("anything"))

    @Test fun onlyBusinessPaymentsLeaveThePhone() {
        assertTrue(MpesaSms.isWanted("MPESA", "TLT4X1ABCD Confirmed. Ksh20.00 received from JANE 0712345678."))
        assertTrue(MpesaSms.isWanted("MPESA", "Transaction TLT4X1ABCD has been reversed."))
        assertFalse(MpesaSms.isWanted("MPESA", "TLT4X1ABCE Confirmed. Ksh500.00 sent to JOHN."))
        assertFalse(MpesaSms.isWanted("0712345678", "Ksh20.00 received from JANE"))
        assertFalse(MpesaSms.isWanted(null, "Ksh20.00 received from JANE"))
    }
}
