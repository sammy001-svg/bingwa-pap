package ke.bingwapap.seller

import android.content.ContentValues
import android.content.Context
import android.database.sqlite.SQLiteDatabase
import android.database.sqlite.SQLiteOpenHelper
import org.json.JSONObject

/** Settings, plus everything the server has not confirmed yet. It survives a crash or a flat battery. */
class Store private constructor(context: Context) : SQLiteOpenHelper(context, "seller.db", null, 1) {
    private val prefs = context.getSharedPreferences("seller", Context.MODE_PRIVATE)

    var server get() = prefs.getString("server", "") ?: ""; set(v) = put("server", v)
    var token get() = prefs.getString("token", null); set(v) = put("token", v)
    var shop get() = prefs.getString("shop", "") ?: ""; set(v) = put("shop", v)
    var simId get() = prefs.getString("sim", null); set(v) = put("sim", v)
    /** Payments before this moment were served by hand, so they are never picked up. */
    var pairedAt get() = prefs.getLong("paired_at", 0); set(v) { prefs.edit().putLong("paired_at", v).apply() }
    var running get() = prefs.getBoolean("running", false); set(v) { prefs.edit().putBoolean("running", v).apply() }

    /** The order being dialled. Written to disk before dialling, so a restart can never dial it again. */
    var current: JSONObject?
        get() = prefs.getString("current", null)?.let(::JSONObject)
        set(v) { check(prefs.edit().putString("current", v?.toString()).commit()) { "Could not save the order" } }

    /** The version of the app that the website offers now. */
    var newest get() = prefs.getInt("newest", 0); set(v) { prefs.edit().putInt("newest", v).apply() }

    var light get() = prefs.getBoolean("light", false); set(v) { prefs.edit().putBoolean("light", v).apply() }

    private fun put(key: String, value: String?) = prefs.edit().putString(key, value).apply()

    override fun onCreate(db: SQLiteDatabase) {
        db.execSQL("create table outbox (id integer primary key autoincrement, path text not null, body text not null)")
        db.execSQL("create table seen (hash text primary key, at integer not null)")
        db.execSQL("create table log (id integer primary key autoincrement, at integer not null, line text not null)")
    }

    override fun onUpgrade(db: SQLiteDatabase, old: Int, new: Int) = Unit

    /** Returns false when this exact message was already taken. */
    fun addMessage(text: String): Boolean {
        val db = writableDatabase
        db.beginTransaction()
        try {
            val hash = java.security.MessageDigest.getInstance("SHA-256").digest(text.toByteArray()).joinToString("") { "%02x".format(it) }
            val row = ContentValues().apply { put("hash", hash); put("at", System.currentTimeMillis()) }
            if (db.insertWithOnConflict("seen", null, row, SQLiteDatabase.CONFLICT_IGNORE) == -1L) return false
            send(db, "messages", JSONObject().put("sender", "MPESA").put("text", text.take(1000)))
            db.delete("seen", "at < ?", arrayOf((System.currentTimeMillis() - 7 * 86_400_000L).toString()))
            db.setTransactionSuccessful()
            return true
        } finally {
            db.endTransaction()
        }
    }

    fun addResult(order: Long, attempt: Int, result: String, reason: String?) =
        send(writableDatabase, "orders/$order/result", JSONObject().put("attempt", attempt).put("result", result).put("reason", reason ?: JSONObject.NULL))

    private fun send(db: SQLiteDatabase, path: String, body: JSONObject) {
        db.insertOrThrow("outbox", null, ContentValues().apply { put("path", path); put("body", body.toString()) })
    }

    data class Item(val id: Long, val path: String, val body: String)

    fun firstUnsent(): Item? = readableDatabase.rawQuery("select id, path, body from outbox order by id limit 1", null).use {
        if (it.moveToFirst()) Item(it.getLong(0), it.getString(1), it.getString(2)) else null
    }

    fun sent(id: Long) = writableDatabase.delete("outbox", "id = ?", arrayOf(id.toString()))

    fun unsentCount(): Long = android.database.DatabaseUtils.queryNumEntries(readableDatabase, "outbox")

    fun log(line: String) {
        writableDatabase.insert("log", null, ContentValues().apply { put("at", System.currentTimeMillis()); put("line", line) })
        writableDatabase.execSQL("delete from log where id <= (select max(id) - 100 from log)")
    }

    /** Like [log], but the same line is not written twice in a row. */
    fun note(line: String) { if (recent(1).firstOrNull()?.second != line) log(line) }

    private fun day() = java.text.SimpleDateFormat("yyyyMMdd", java.util.Locale.ENGLISH).format(java.util.Date())

    /** Counts for today on this phone: payments, delivered or problems. The portal has the figures of the whole shop. */
    fun count(what: String) {
        val before = today(what)
        prefs.edit().apply {
            if (prefs.getString("day", null) != day()) COUNTS.forEach { remove("day_$it") }
            putString("day", day()).putInt("day_$what", before + 1)
        }.apply()
    }

    fun today(what: String) = if (prefs.getString("day", null) == day()) prefs.getInt("day_$what", 0) else 0

    fun recent(most: Int): List<Pair<Long, String>> = readableDatabase.rawQuery("select at, line from log order by id desc limit $most", null).use {
        buildList { while (it.moveToNext()) add(it.getLong(0) to it.getString(1)) }
    }

    fun unpair() {
        prefs.edit().remove("token").remove("current").remove("day").putBoolean("running", false).commit()
        writableDatabase.delete("outbox", null, null)
    }

    companion object {
        private val COUNTS = listOf("payments", "delivered", "problems")
        @Volatile private var one: Store? = null
        fun get(context: Context): Store = one ?: synchronized(this) { one ?: Store(context.applicationContext).also { one = it } }
    }
}
