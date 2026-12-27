package id.my.thesolutionid.admin

import android.content.ContentValues
import android.content.Context
import android.net.Uri
import android.os.Build
import android.os.Environment
import android.provider.MediaStore
import android.webkit.CookieManager
import android.webkit.URLUtil
import androidx.core.content.FileProvider
import java.io.File
import java.io.IOException
import java.io.InputStream
import java.net.HttpURLConnection
import java.net.URL

/** Fetches invoices, receipts and exports with the panel's login session. Call off the main thread. */
class Documents(private val context: Context) {

    class SessionExpired : IOException()

    /** [inDownloads] is true when the file was also kept in the public Download folder. */
    class Saved(val uri: Uri, val name: String, val mime: String, val inDownloads: Boolean)

    fun fetch(url: String, userAgent: String): Saved {
        val connection = URL(url).openConnection() as HttpURLConnection
        try {
            connection.instanceFollowRedirects = false
            connection.connectTimeout = 15_000
            connection.readTimeout = 60_000
            connection.setRequestProperty("User-Agent", userAgent)
            CookieManager.getInstance().getCookie(url)?.let { connection.setRequestProperty("Cookie", it) }

            val code = connection.responseCode
            if (code in 300..399) throw SessionExpired()
            if (code != 200) throw IOException("HTTP $code")

            val disposition = connection.getHeaderField("Content-Disposition").orEmpty()
            val mime = connection.contentType?.substringBefore(';')?.trim() ?: "application/octet-stream"
            val name = fileName(url, disposition, mime)
            val attachment = disposition.startsWith("attachment", ignoreCase = true)

            return connection.inputStream.use { input ->
                if (attachment && Build.VERSION.SDK_INT >= Build.VERSION_CODES.Q) {
                    Saved(saveToDownloads(input, name, mime), name, mime, true)
                } else {
                    Saved(saveToCache(input, name), name, mime, false)
                }
            }
        } finally {
            connection.disconnect()
        }
    }

    private fun fileName(url: String, disposition: String, mime: String): String {
        val sent = Regex("filename=\"?([^\";]+)\"?", RegexOption.IGNORE_CASE).find(disposition)?.groupValues?.get(1)
        return (sent ?: URLUtil.guessFileName(url, null, mime))
            .replace(Regex("[^A-Za-z0-9._ -]"), "_")
            .trimStart('.')
            .ifBlank { "dokumen" }
    }

    private fun saveToCache(input: InputStream, name: String): Uri {
        val folder = File(context.cacheDir, "documents").apply { mkdirs() }
        // Client documents should not pile up on the phone: keep them for a day.
        val yesterday = System.currentTimeMillis() - 24 * 60 * 60 * 1000L
        folder.listFiles()?.filter { it.lastModified() < yesterday }?.forEach { it.delete() }

        val file = File(folder, name)
        file.outputStream().use { input.copyTo(it) }
        return FileProvider.getUriForFile(context, "${context.packageName}.files", file)
    }

    private fun saveToDownloads(input: InputStream, name: String, mime: String): Uri {
        val resolver = context.contentResolver
        val values = ContentValues().apply {
            put(MediaStore.Downloads.DISPLAY_NAME, name)
            put(MediaStore.Downloads.MIME_TYPE, mime)
            put(MediaStore.Downloads.RELATIVE_PATH, Environment.DIRECTORY_DOWNLOADS)
            put(MediaStore.Downloads.IS_PENDING, 1)
        }
        val uri = resolver.insert(MediaStore.Downloads.EXTERNAL_CONTENT_URI, values) ?: throw IOException("MediaStore")
        try {
            (resolver.openOutputStream(uri) ?: throw IOException("MediaStore")).use { input.copyTo(it) }
            resolver.update(uri, ContentValues().apply { put(MediaStore.Downloads.IS_PENDING, 0) }, null, null)
            return uri
        } catch (e: IOException) {
            resolver.delete(uri, null, null)
            throw e
        }
    }
}
