package ke.bingwapap.seller

import android.animation.ValueAnimator
import android.annotation.SuppressLint
import android.content.Context
import android.graphics.Canvas
import android.graphics.Color
import android.graphics.ColorFilter
import android.graphics.LinearGradient
import android.graphics.Paint
import android.graphics.PixelFormat
import android.graphics.RadialGradient
import android.graphics.Rect
import android.graphics.RectF
import android.graphics.Shader
import android.graphics.SweepGradient
import android.graphics.Typeface
import android.graphics.drawable.Drawable
import android.os.Build
import android.os.SystemClock
import android.view.View
import android.widget.Button
import kotlin.math.min

/** The portal's colours and letters. Dark is the normal look; the light one is for shops in bright sun. */
class Look(private val c: Context, val dark: Boolean) {
    private fun pick(night: String, day: String) = Color.parseColor(if (dark) night else day)

    val back = pick("#050C08", "#EEF6F1")
    val backTop = pick("#0C2A1B", "#D5EFE0")
    val cardTop = pick("#14261C", "#FFFFFF")
    val card = pick("#0E1C15", "#FFFFFF")
    val edge = pick("#22392D", "#CBDFD4")
    val line = pick("#2B4839", "#D3E6DB")
    val raise = pick("#1B3226", "#E3EFE8")
    val field = pick("#08130E", "#F7FBF9")
    val bar = pick("#0B1711", "#FFFFFF")
    val ink = pick("#ECF8F1", "#0B3B2A")
    val soft = pick("#9FBCAE", "#4F665B")
    val green = pick("#2BF29A", "#088045")
    val mango = pick("#FFC02E", "#A86A00")
    val cyan = pick("#3FD4FF", "#0A6E94")
    val coral = pick("#FF8A66", "#C23A17")
    val onGreen = pick("#03140B", "#FFFFFF")

    val plain: Typeface = face(c, "figtree-400")
    val strong: Typeface = face(c, "figtree-600")
    val title: Typeface = face(c, "gabarito-800")

    fun dp(n: Number) = n.toFloat() * c.resources.displayMetrics.density

    fun icon(id: Int, color: Int): Drawable = c.getDrawable(id)!!.mutate().apply { setTint(color) }

    fun panel(neon: Int? = null) = Panel(this, cardTop, card, if (neon == null) edge else mix(neon, card, if (dark) .55f else .5f), if (neon == null) line else mix(neon, card, if (dark) .6f else .45f), neon)

    /** A soft tile behind an icon, in the icon's own colour. */
    fun chip(color: Int) = Panel(this, clear(color, if (dark) .2f else .13f), clear(color, if (dark) .13f else .13f), Color.TRANSPARENT, clear(color, .3f), null, 12f, 0f)

    companion object {
        private val faces = HashMap<String, Typeface>()

        private fun face(c: Context, name: String) = faces.getOrPut(name) { Typeface.createFromAsset(c.assets, "fonts/$name.ttf") }

        fun clear(color: Int, part: Float) = Color.argb((part * 255).toInt(), Color.red(color), Color.green(color), Color.blue(color))

        /** [part] of the first colour, the rest from the second. */
        fun mix(a: Int, b: Int, part: Float): Int {
            fun of(x: Int, y: Int) = (x * part + y * (1 - part)).toInt()
            return Color.rgb(of(Color.red(a), Color.red(b)), of(Color.green(a), Color.green(b)), of(Color.blue(a), Color.blue(b)))
        }
    }
}

/** A raised card with a thick lower edge and, when asked, a lit neon tube on top. */
class Panel(look: Look, private val top: Int, private val bottom: Int, private val edge: Int, private val line: Int, private val neon: Int? = null, radius: Float = 20f, depth: Float = 4f) : Drawable() {
    private val fill = Paint(Paint.ANTI_ALIAS_FLAG)
    private val stroke = Paint(Paint.ANTI_ALIAS_FLAG).apply { style = Paint.Style.STROKE; strokeWidth = look.dp(1.2f); color = line }
    private val radius = look.dp(radius)
    private val one = look.dp(1)
    private val room = RectF()
    private val part = RectF()
    val depth = look.dp(depth)
    var down = false
        set(v) { if (field != v) { field = v; invalidateSelf() } }

    override fun onBoundsChange(bounds: Rect) {
        fill.shader = null
        room.set(bounds)
    }

    override fun draw(canvas: Canvas) {
        val sunk = if (down) depth * .8f else 0f
        if (depth > 0 && edge != Color.TRANSPARENT) {
            fill.shader = null
            fill.color = edge
            part.set(room.left, room.top + depth, room.right, room.bottom)
            canvas.drawRoundRect(part, radius, radius, fill)
        }
        part.set(room.left, room.top + sunk, room.right, room.bottom - depth + sunk)
        fill.color = Color.BLACK
        fill.shader = LinearGradient(0f, part.top, 0f, part.bottom, top, bottom, Shader.TileMode.CLAMP)
        canvas.drawRoundRect(part, radius, radius, fill)
        part.inset(stroke.strokeWidth / 2, stroke.strokeWidth / 2)
        if (line != Color.TRANSPARENT) canvas.drawRoundRect(part, radius, radius, stroke)

        neon?.let {
            fill.shader = null
            val from = room.left + radius
            for ((size, light) in listOf(9f to .10f, 6f to .16f, 3.5f to .3f, 1.5f to 1f)) {
                fill.color = Look.clear(it, light)
                part.set(from - one * size, room.top + one - one * size, from + one * (44 + size), room.top + one + one * size)
                canvas.drawRoundRect(part, one * size, one * size, fill)
            }
        }
    }

    override fun setAlpha(alpha: Int) = Unit
    override fun setColorFilter(filter: ColorFilter?) = Unit
    @Deprecated("Deprecated in Java") override fun getOpacity() = PixelFormat.TRANSLUCENT
}

enum class Push { MAIN, PLAIN, DANGER }

/** A button that goes down when pressed. */
@SuppressLint("ViewConstructor", "AppCompatCustomView")
class PushButton(context: Context, look: Look, label: String, kind: Push, small: Boolean = false) : Button(context) {
    // Android asks for the button's state before there is a panel.
    private var panel: Panel? = null

    init {
        val tone = when (kind) { Push.MAIN -> look.green; Push.PLAIN -> look.ink; Push.DANGER -> look.coral }
        val panel = if (kind == Push.MAIN) Panel(look, Look.mix(Color.WHITE, look.green, if (look.dark) .14f else .08f), Look.mix(look.green, Color.BLACK, .82f), Look.mix(look.green, Color.BLACK, .45f), Color.TRANSPARENT, null, if (small) 12f else 15f)
        else Panel(look, look.raise, Look.mix(look.raise, look.card, .5f), look.edge, if (kind == Push.DANGER) Look.mix(look.coral, look.card, .5f) else look.line, null, if (small) 12f else 15f, if (small) 3f else 4f)
        this.panel = panel
        background = panel
        text = label
        isAllCaps = false
        typeface = look.strong
        textSize = if (small) 15f else 17f
        setTextColor(if (kind == Push.MAIN) look.onGreen else tone)
        stateListAnimator = null
        includeFontPadding = false
        minHeight = 0
        minimumHeight = look.dp(if (small) 44 else 56).toInt()
        minWidth = 0
        minimumWidth = 0
        val side = look.dp(if (small) 16 else 20).toInt()
        setPadding(side, look.dp(8).toInt(), side, look.dp(8).toInt() + panel.depth.toInt())
    }

    override fun drawableStateChanged() {
        super.drawableStateChanged()
        val panel = panel ?: return
        panel.down = isPressed
        scrollTo(0, if (isPressed) -(panel.depth * .8f).toInt() else 0)
        alpha = if (isEnabled) 1f else .5f
    }
}

/** The big light on the first page. It turns while the phone is selling. */
@SuppressLint("ViewConstructor")
class Ring(context: Context, private val look: Look, private val color: Int, icon: Int, private val live: Boolean, private val fast: Boolean) : View(context) {
    private val picture = look.icon(icon, color)
    private val line = Paint(Paint.ANTI_ALIAS_FLAG).apply { style = Paint.Style.STROKE; strokeCap = Paint.Cap.ROUND }
    private val fill = Paint(Paint.ANTI_ALIAS_FLAG)
    private val box = RectF()
    private var halo: Shader? = null
    private var tail: Shader? = null
    private var disc: Shader? = null
    private val moves = live && (Build.VERSION.SDK_INT < 26 || ValueAnimator.areAnimatorsEnabled())

    init { importantForAccessibility = IMPORTANT_FOR_ACCESSIBILITY_NO }

    override fun onSizeChanged(w: Int, h: Int, oldW: Int, oldH: Int) {
        val x = w / 2f
        val y = h / 2f
        val all = min(x, y)
        val r = all - look.dp(30)
        box.set(x - r, y - r, x + r, y + r)
        halo = RadialGradient(x, y, all, intArrayOf(Look.clear(color, 0f), Look.clear(color, if (look.dark) .34f else .2f), Look.clear(color, 0f)), floatArrayOf((r - look.dp(26)) / all, r / all, 1f), Shader.TileMode.CLAMP)
        tail = SweepGradient(x, y, intArrayOf(Look.clear(color, .06f), color, color), floatArrayOf(0f, .74f, 1f))
        disc = LinearGradient(0f, y - r, 0f, y + r, look.raise, look.card, Shader.TileMode.CLAMP)
        val half = look.dp(27).toInt()
        picture.setBounds(x.toInt() - half, y.toInt() - half, x.toInt() + half, y.toInt() + half)
    }

    override fun onDraw(canvas: Canvas) {
        val x = width / 2f
        val y = height / 2f
        val r = box.width() / 2
        val turn = if (moves) { val time = if (fast) 1100L else 4200L; SystemClock.uptimeMillis() % time * 360f / time } else 200f

        fill.shader = halo
        canvas.drawCircle(x, y, min(x, y), fill)
        fill.shader = null
        fill.color = Look.mix(look.edge, Color.BLACK, if (look.dark) .7f else .96f)
        canvas.drawCircle(x, y + look.dp(4), r - look.dp(16), fill)
        fill.shader = disc
        canvas.drawCircle(x, y, r - look.dp(16), fill)

        line.shader = null
        line.strokeWidth = look.dp(12)
        line.color = look.raise
        canvas.drawCircle(x, y, r, line)
        if (live) {
            canvas.save()
            canvas.rotate(turn, x, y)
            line.shader = tail
            canvas.drawArc(box, 6f, 262f, false, line)
            // The bright head of the light.
            canvas.rotate(268f, x, y)
            fill.shader = null
            for ((size, light) in listOf(13f to .18f, 9f to .35f, 6f to 1f)) {
                fill.color = Look.clear(color, light)
                canvas.drawCircle(x + r, y, look.dp(size), fill)
            }
            fill.color = Look.mix(Color.WHITE, color, .75f)
            canvas.drawCircle(x + r, y, look.dp(2.6f), fill)
            canvas.restore()
        } else {
            line.color = color
            canvas.drawArc(box, 135f, 270f, false, line)
        }
        picture.draw(canvas)
        if (moves) postInvalidateDelayed(33)
    }
}

/** What a line in the activity list is about. */
enum class Kind {
    PAYMENT, DELIVERED, RETRY, PROBLEM, NOTE;

    companion object {
        private val problems = listOf("Failed", "Check ", "Payment needs you", "A payment was reversed", "Not accepted", "The SMS receipt could not", "Android stopped", "This phone was removed")

        fun of(line: String) = when {
            line.startsWith("Delivered") -> DELIVERED
            line == "Payment received" -> PAYMENT
            line.startsWith("Network busy") -> RETRY
            problems.any(line::startsWith) -> PROBLEM
            else -> NOTE
        }
    }
}
