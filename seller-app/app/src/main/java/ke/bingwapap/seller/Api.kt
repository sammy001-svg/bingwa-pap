package ke.bingwapap.seller

import org.json.JSONException
import org.json.JSONObject
import java.io.IOException
import java.net.HttpURLConnection
import java.net.URL

class Api(private val store: Store) {
    class Refused(val code: Int, message: String) : Exception(message)

    /** Throws IOException when it is worth trying again, Refused when it is not. */
    fun post(path: String, body: String, token: String? = store.token): JSONObject {
        val c = URL("${store.server}/api/device/$path").openConnection() as HttpURLConnection
        try {
            c.requestMethod = "POST"
            c.connectTimeout = 15_000
            c.readTimeout = 25_000
            c.instanceFollowRedirects = false
            c.doOutput = true
            c.setRequestProperty("Content-Type", "application/json")
            c.setRequestProperty("Accept", "application/json")
            token?.let { c.setRequestProperty("Authorization", "Bearer $it") }
            c.outputStream.use { it.write(body.toByteArray()) }
            val code = c.responseCode
            val text = (if (code < 400) c.inputStream else c.errorStream)?.bufferedReader()?.use { it.readText() } ?: ""
            val json = try { JSONObject(text) } catch (e: JSONException) { null }
            return when {
                code in 200..299 && json != null -> json
                // Only our own server's JSON refusals are final; proxies and maintenance pages are not.
                code in setOf(401, 404, 409, 422) && json != null -> throw Refused(code, json.optString("message", "Error $code"))
                else -> throw IOException("Server answered $code")
            }
        } finally {
            c.disconnect()
        }
    }
}
