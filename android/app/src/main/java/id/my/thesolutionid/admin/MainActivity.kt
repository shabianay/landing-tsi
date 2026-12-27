package id.my.thesolutionid.admin

import android.annotation.SuppressLint
import android.app.AlertDialog
import android.content.ActivityNotFoundException
import android.content.ClipData
import android.content.Intent
import android.graphics.Bitmap
import android.graphics.Color
import android.net.Uri
import android.os.Bundle
import android.os.Message
import android.view.View
import android.webkit.CookieManager
import android.webkit.JsResult
import android.webkit.RenderProcessGoneDetail
import android.webkit.ValueCallback
import android.webkit.WebChromeClient
import android.webkit.WebResourceError
import android.webkit.WebResourceRequest
import android.webkit.WebSettings
import android.webkit.WebView
import android.webkit.WebViewClient
import android.widget.ProgressBar
import android.widget.Toast
import androidx.activity.ComponentActivity
import androidx.activity.OnBackPressedCallback
import androidx.activity.SystemBarStyle
import androidx.activity.enableEdgeToEdge
import androidx.activity.result.contract.ActivityResultContracts
import androidx.core.view.ViewCompat
import androidx.core.view.WindowInsetsCompat
import androidx.swiperefreshlayout.widget.SwipeRefreshLayout
import java.io.IOException
import java.util.concurrent.Executors

/**
 * The website's /admin panel as an app. Panel pages stay inside; everything else
 * (WhatsApp, email, the public site) opens in the app that owns it.
 */
class MainActivity : ComponentActivity() {

    private lateinit var web: PanelWebView
    private lateinit var refresh: SwipeRefreshLayout
    private lateinit var progress: ProgressBar
    private lateinit var offline: View

    private val base: Uri = Uri.parse(BuildConfig.BASE_URL)
    private val home = "${BuildConfig.BASE_URL}/admin"
    private val background = Executors.newSingleThreadExecutor()
    private var popup: WebView? = null
    private var loadFailed = false

    private var fileCallback: ValueCallback<Array<Uri>>? = null
    private val filePicker = registerForActivityResult(ActivityResultContracts.StartActivityForResult()) { result ->
        fileCallback?.onReceiveValue(WebChromeClient.FileChooserParams.parseResult(result.resultCode, result.data))
        fileCallback = null
    }

    override fun onCreate(savedInstanceState: Bundle?) {
        enableEdgeToEdge(SystemBarStyle.dark(Color.TRANSPARENT), SystemBarStyle.dark(Color.TRANSPARENT))
        super.onCreate(savedInstanceState)
        setContentView(R.layout.activity_main)

        web = findViewById(R.id.web)
        refresh = findViewById(R.id.refresh)
        progress = findViewById(R.id.progress)
        offline = findViewById(R.id.offline)

        // Keep the panel clear of the status bar, camera cut-out, gesture bar and keyboard.
        ViewCompat.setOnApplyWindowInsetsListener(findViewById(R.id.root)) { view, insets ->
            val space = insets.getInsets(
                WindowInsetsCompat.Type.systemBars() or
                    WindowInsetsCompat.Type.displayCutout() or
                    WindowInsetsCompat.Type.ime()
            )
            view.setPadding(space.left, space.top, space.right, space.bottom)
            WindowInsetsCompat.CONSUMED
        }

        refresh.setColorSchemeResources(R.color.link)
        refresh.setOnChildScrollUpCallback { _, _ -> !web.canPull }
        refresh.setOnRefreshListener { web.reload() }
        findViewById<View>(R.id.retry).setOnClickListener { retry() }

        configure(web)
        web.setBackgroundColor(getColor(R.color.ground))
        web.webViewClient = PanelClient()
        web.webChromeClient = PanelChrome()

        onBackPressedDispatcher.addCallback(this, object : OnBackPressedCallback(true) {
            override fun handleOnBackPressed() {
                if (web.canGoBack()) web.goBack() else moveTaskToBack(true)
            }
        })

        if (savedInstanceState == null || web.restoreState(savedInstanceState) == null) web.loadUrl(home)
    }

    override fun onSaveInstanceState(outState: Bundle) {
        super.onSaveInstanceState(outState)
        web.saveState(outState)
    }

    override fun onPause() {
        super.onPause()
        CookieManager.getInstance().flush()
    }

    override fun onDestroy() {
        closePopup()
        background.shutdown()
        web.destroy()
        super.onDestroy()
    }

    @SuppressLint("SetJavaScriptEnabled")
    private fun configure(view: WebView) {
        view.settings.apply {
            javaScriptEnabled = true
            domStorageEnabled = true
            allowFileAccess = false
            allowContentAccess = false
            mixedContentMode = WebSettings.MIXED_CONTENT_NEVER_ALLOW
            setSupportMultipleWindows(true)
            userAgentString = "$userAgentString TSIAdmin/${BuildConfig.VERSION_NAME}"
        }
        CookieManager.getInstance().setAcceptThirdPartyCookies(view, false)
        view.setDownloadListener { url, _, _, _, _ ->
            if (isOurs(Uri.parse(url))) openDocument(url) else openOutside(Uri.parse(url))
        }
    }

    // Where a link belongs

    private fun isOurs(uri: Uri) =
        uri.scheme == base.scheme && uri.host == base.host && uri.port == base.port

    private fun isPanel(uri: Uri) =
        isOurs(uri) && uri.pathSegments.firstOrNull() in PANEL_PATHS

    private fun openOutside(uri: Uri) {
        // Pages must not be able to start arbitrary components (intent:, file:, content: ...).
        if (uri.scheme !in OUTSIDE_SCHEMES) return
        try {
            startActivity(Intent(Intent.ACTION_VIEW, uri).addCategory(Intent.CATEGORY_BROWSABLE))
        } catch (_: ActivityNotFoundException) {
            toast(getString(R.string.no_app))
        }
    }

    private fun retry() {
        offline.visibility = View.GONE
        if (web.url == null) web.loadUrl(home) else web.reload()
    }

    // Documents

    private fun openDocument(url: String) {
        toast(getString(R.string.downloading))
        val userAgent = web.settings.userAgentString
        background.execute {
            try {
                val saved = Documents(applicationContext).fetch(url, userAgent)
                runOnUiThread { if (!isDestroyed) show(saved) }
            } catch (_: Documents.SessionExpired) {
                runOnUiThread {
                    if (!isDestroyed) {
                        toast(getString(R.string.session_expired))
                        web.loadUrl(home)
                    }
                }
            } catch (_: IOException) {
                runOnUiThread { toast(getString(R.string.download_failed)) }
            }
        }
    }

    private fun show(saved: Documents.Saved) {
        if (saved.inDownloads) toast(getString(R.string.saved_to_downloads, saved.name))
        val view = Intent(Intent.ACTION_VIEW)
            .setDataAndType(saved.uri, saved.mime)
            .addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION)
        try {
            startActivity(view)
        } catch (_: ActivityNotFoundException) {
            if (saved.inDownloads) return
            // No PDF viewer installed: offer to share or save it instead.
            val send = Intent(Intent.ACTION_SEND)
                .setType(saved.mime)
                .putExtra(Intent.EXTRA_STREAM, saved.uri)
                .addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION)
            send.clipData = ClipData.newRawUri(saved.name, saved.uri)
            startActivity(Intent.createChooser(send, getString(R.string.open_with)))
        }
    }

    private fun toast(text: String) = Toast.makeText(this, text, Toast.LENGTH_SHORT).show()

    // Main window

    private inner class PanelClient : WebViewClient() {

        override fun shouldOverrideUrlLoading(view: WebView, request: WebResourceRequest): Boolean {
            val uri = request.url
            if (!request.isForMainFrame || isPanel(uri)) return false
            // Logging out redirects to the public home page: show the login form instead.
            if (isOurs(uri) && request.isRedirect) view.loadUrl(home) else openOutside(uri)
            return true
        }

        override fun onPageStarted(view: WebView, url: String, favicon: Bitmap?) {
            loadFailed = false
        }

        override fun onPageFinished(view: WebView, url: String) {
            refresh.isRefreshing = false
            CookieManager.getInstance().flush()
            if (!loadFailed) offline.visibility = View.GONE
            if (Uri.parse(url).path == "/login") {
                view.clearHistory()
                // Without "Ingat saya" the session ends after two hours; on a personal phone default it on.
                view.evaluateJavascript("document.getElementById('remember_me')?.setAttribute('checked','')", null)
            }
        }

        override fun onReceivedError(view: WebView, request: WebResourceRequest, error: WebResourceError) {
            if (!request.isForMainFrame) return
            loadFailed = true
            refresh.isRefreshing = false
            offline.visibility = View.VISIBLE
        }

        override fun onRenderProcessGone(view: WebView, detail: RenderProcessGoneDetail): Boolean {
            // Android reclaimed the page's memory; start again instead of crashing.
            recreate()
            return true
        }
    }

    private inner class PanelChrome : WebChromeClient() {

        override fun onProgressChanged(view: WebView, value: Int) {
            progress.progress = value
            progress.visibility = if (value < 100) View.VISIBLE else View.GONE
        }

        override fun onJsAlert(view: WebView, url: String, message: String, result: JsResult): Boolean {
            AlertDialog.Builder(this@MainActivity)
                .setMessage(message)
                .setPositiveButton(R.string.ok) { _, _ -> result.confirm() }
                .setOnCancelListener { result.cancel() }
                .show()
            return true
        }

        override fun onJsConfirm(view: WebView, url: String, message: String, result: JsResult): Boolean {
            AlertDialog.Builder(this@MainActivity)
                .setMessage(message)
                .setPositiveButton(R.string.yes) { _, _ -> result.confirm() }
                .setNegativeButton(R.string.cancel) { _, _ -> result.cancel() }
                .setOnCancelListener { result.cancel() }
                .show()
            return true
        }

        override fun onShowFileChooser(
            view: WebView,
            callback: ValueCallback<Array<Uri>>,
            params: FileChooserParams
        ): Boolean {
            fileCallback?.onReceiveValue(null)
            fileCallback = callback

            val types = params.acceptTypes.flatMap { it.split(',') }.map { it.trim() }.filter { it.isNotEmpty() }
            val intent = Intent(Intent.ACTION_GET_CONTENT).addCategory(Intent.CATEGORY_OPENABLE).setType("*/*")
            // Extensions such as ".json" have no reliable type on Android, so then show every file.
            if (types.isNotEmpty() && types.all { '/' in it }) {
                intent.putExtra(Intent.EXTRA_MIME_TYPES, types.toTypedArray())
            }
            return try {
                filePicker.launch(intent)
                true
            } catch (_: ActivityNotFoundException) {
                fileCallback = null
                false
            }
        }

        override fun onCreateWindow(view: WebView, isDialog: Boolean, isUserGesture: Boolean, message: Message): Boolean {
            if (!isUserGesture) return false
            closePopup()
            // target="_blank": an unseen window finds out where the link leads, then hands it over.
            val hidden = WebView(this@MainActivity)
            popup = hidden
            configure(hidden)
            hidden.webViewClient = PopupClient()
            (message.obj as WebView.WebViewTransport).webView = hidden
            message.sendToTarget()
            return true
        }
    }

    // target="_blank" links and forms

    private inner class PopupClient : WebViewClient() {

        override fun shouldOverrideUrlLoading(view: WebView, request: WebResourceRequest): Boolean {
            if (isPanel(request.url)) return false
            openOutside(request.url)
            view.post { closePopup(view) }
            return true
        }

        // Only reached by real pages: PDFs go to the download listener, other sites to openOutside().
        override fun onPageFinished(view: WebView, url: String) {
            val uri = Uri.parse(url)
            if (view !== popup || !isOurs(uri)) return
            if (isPanel(uri)) web.loadUrl(url) else openOutside(uri)
            view.post { closePopup(view) }
        }

        override fun onRenderProcessGone(view: WebView, detail: RenderProcessGoneDetail): Boolean {
            closePopup(view)
            return true
        }
    }

    private fun closePopup(view: WebView? = popup) {
        if (view == null || view !== popup) return
        popup = null
        view.destroy()
    }

    private companion object {
        val PANEL_PATHS = setOf("admin", "login", "logout", "profile", "lang")
        val OUTSIDE_SCHEMES = setOf("https", "http", "mailto", "tel", "whatsapp")
    }
}
