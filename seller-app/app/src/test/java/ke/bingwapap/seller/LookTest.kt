package ke.bingwapap.seller

import org.junit.Assert.assertEquals
import org.junit.Test

class LookTest {
    /** Every line the seller writes must get the right picture, because the colour tells the agent what to do. */
    @Test fun activityLines() {
        mapOf(
            "Payment received" to Kind.PAYMENT, "Payment needs you. Open the portal." to Kind.PROBLEM, "A payment was reversed" to Kind.PROBLEM,
            "Delivered 1GB, 1 hour" to Kind.DELIVERED, "Network busy, 1GB, 1 hour will be tried again" to Kind.RETRY, "Failed 1GB, 1 hour. No airtime" to Kind.PROBLEM,
            "Check 1GB, 1 hour before sending again" to Kind.PROBLEM, "Not accepted: Error 422" to Kind.PROBLEM, "Practice receipt, not sent: Hi Jane" to Kind.NOTE,
        ).forEach { (line, kind) -> assertEquals(line, kind, Kind.of(line)) }
    }
}
