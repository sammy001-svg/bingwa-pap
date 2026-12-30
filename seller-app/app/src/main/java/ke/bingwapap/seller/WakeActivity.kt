package ke.bingwapap.seller

import android.app.Activity
import android.app.KeyguardManager
import android.content.Context
import android.content.Intent
import android.os.Build
import android.os.Bundle
import android.os.Handler
import android.os.Looper
import android.view.WindowManager

/**
 * Slides away a lock screen that has no PIN, so that the *180# menu can be seen and answered on a phone nobody is holding.
 * Android never lets this pass a PIN, pattern or password.
 */
class WakeActivity : Activity() {
    override fun onCreate(state: Bundle?) {
        super.onCreate(state)
        if (Build.VERSION.SDK_INT >= 27) {
            setShowWhenLocked(true)
            setTurnScreenOn(true)
        }
        @Suppress("DEPRECATION")
        window.addFlags(WindowManager.LayoutParams.FLAG_SHOW_WHEN_LOCKED or WindowManager.LayoutParams.FLAG_TURN_SCREEN_ON or WindowManager.LayoutParams.FLAG_DISMISS_KEYGUARD)
        if (Build.VERSION.SDK_INT >= 26) getSystemService(KeyguardManager::class.java).requestDismissKeyguard(this, object : KeyguardManager.KeyguardDismissCallback() {
            override fun onDismissSucceeded() = finish()
            override fun onDismissError() = finish()
            override fun onDismissCancelled() = finish()
        })
        Handler(Looper.getMainLooper()).postDelayed({ if (!isFinishing) finish() }, WAIT)
    }

    companion object {
        private const val WAIT = 3_000L

        /** Waits at most a moment. If it does not work, the bundle is still tried, as before. */
        fun open(from: Context) {
            val guard = from.getSystemService(KeyguardManager::class.java)
            if (!guard.isKeyguardLocked || guard.isDeviceLocked) return
            try {
                from.startActivity(Intent(from, WakeActivity::class.java).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_NO_ANIMATION))
            } catch (e: RuntimeException) {
                return
            }
            val end = System.currentTimeMillis() + WAIT
            while (guard.isKeyguardLocked && System.currentTimeMillis() < end) Thread.sleep(100)
        }
    }
}
