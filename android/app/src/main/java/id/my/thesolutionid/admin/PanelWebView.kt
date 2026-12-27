package id.my.thesolutionid.admin

import android.annotation.SuppressLint
import android.content.Context
import android.util.AttributeSet
import android.view.MotionEvent
import android.webkit.WebView

/**
 * Decides when pull-to-refresh is safe. At each touch the page is asked whether the finger is on
 * something that scrolls by itself (the menu drawer) or a form has unsaved input; both block it.
 */
class PanelWebView @JvmOverloads constructor(context: Context, attrs: AttributeSet? = null) :
    WebView(context, attrs) {

    // True between touches: SwipeRefreshLayout only follows a finger it was allowed to see go down.
    private var pullAllowed = true
    private var touch = 0

    val canPull get() = pullAllowed && scrollY == 0

    @SuppressLint("ClickableViewAccessibility")
    override fun onTouchEvent(event: MotionEvent): Boolean {
        when (event.actionMasked) {
            MotionEvent.ACTION_DOWN -> {
                pullAllowed = false
                val current = ++touch
                val density = resources.displayMetrics.density
                evaluateJavascript("($PULL_CHECK)(${event.x / density}, ${event.y / density})") { answer ->
                    if (current == touch) pullAllowed = answer == "true"
                }
            }
            MotionEvent.ACTION_UP, MotionEvent.ACTION_CANCEL -> {
                touch++
                pullAllowed = true
            }
        }
        return super.onTouchEvent(event)
    }

    private companion object {
        const val PULL_CHECK = """function (x, y) {
            for (let e = document.elementFromPoint(x, y); e && e !== document.body && e !== document.documentElement; e = e.parentElement) {
                if (e.id === 'admin-sidebar' || e.id === 'admin-sidebar-overlay') return false;
                if (e.scrollHeight > e.clientHeight + 1 && /auto|scroll/.test(getComputedStyle(e).overflowY)) return false;
            }
            return ![...document.querySelectorAll('input:not([type=hidden]), textarea')].some((f) =>
                f.type === 'checkbox' || f.type === 'radio' ? f.checked !== f.defaultChecked : f.value !== f.defaultValue);
        }"""
    }
}
