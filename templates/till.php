<?php
/** Payment page for a till. Uses $order and $data from CipherPay_Till::page(). */
defined('ABSPATH') || exit;
?>
<!doctype html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title><?php esc_html_e('Pay with Zcash (ZEC)', 'cipherpay-for-woocommerce'); ?></title>
<style>
*{box-sizing:border-box}
body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;padding:20px;background:#fff;color:#0f172a;font:16px/1.5 system-ui,sans-serif;text-align:center}
main{width:100%;max-width:360px}
.amount{font-size:36px;font-weight:700;line-height:1.2}
.zec{color:#475569;font-variant-numeric:tabular-nums}
#qr{display:block;width:100%;max-width:280px;margin:16px auto;image-rendering:pixelated}
#text{min-height:3em;margin:16px 0}
button{width:100%;min-height:48px;padding:10px;border:1px solid #94a3b8;border-radius:8px;background:#fff;color:inherit;font:inherit;cursor:pointer}
button:disabled{opacity:.5;cursor:default}
button:focus-visible{outline:3px solid #0e7490;outline-offset:2px}
[hidden]{display:none!important}
</style>
</head>
<body>
<main>
    <div class="amount"><?php echo wp_kses_post($order->get_formatted_order_total()); ?></div>
    <div class="zec"><?php echo esc_html($data['zec'] ? $data['zec'] . ' ZEC' : ''); ?></div>
    <img id="qr" hidden alt="<?php esc_attr_e('Zcash payment code', 'cipherpay-for-woocommerce'); ?>" src="<?php echo esc_url($data['qr']); ?>">
    <p id="text" role="status"><?php echo esc_html($data['text']['starting']); ?></p>
    <button id="cancel" type="button"><?php esc_html_e('Cancel payment', 'cipherpay-for-woocommerce'); ?></button>
    <button id="back" type="button" hidden><?php esc_html_e('Go back', 'cipherpay-for-woocommerce'); ?></button>
</main>
<script>
(function () {
    var data = <?php echo wp_json_encode($data, JSON_HEX_TAG | JSON_HEX_AMP); ?>;
    var qr = document.getElementById('qr'), text = document.getElementById('text');
    var cancel = document.getElementById('cancel'), back = document.getElementById('back');
    var done = false, warned = false, shown = '', left = '', failures = 0;

    function show(state, value) {
        // After a while without an answer the code may have expired or been replaced.
        failures = state === 'offline' ? failures + 1 : 0;
        if (failures >= 3) qr.hidden = true;
        if (state === shown && (value || '') === left) return;
        var open = state === 'pending' || state === 'underpaid';
        if (state === 'underpaid' && value !== left) qr.src = data.qr + '?left=' + encodeURIComponent(value);
        if (state !== 'offline') qr.hidden = !open;
        shown = state; left = value || ''; warned = false;
        text.textContent = data.text[state].replace('%s', left);
        cancel.hidden = !(state === 'pending' || state === 'offline');
        back.hidden = state === 'pending' || state === 'offline' || state === 'paid';
    }

    function call(method, more) {
        return fetch(data.status + (more || ''), { method: method, cache: 'no-store', credentials: 'omit', signal: AbortSignal.timeout ? AbortSignal.timeout(15000) : undefined }).then(function (r) {
            // Another code has taken this one's place, for example after the cart changed.
            if (r.status === 404 && method === 'GET') return { state: 'closed' };
            if (!r.ok) throw new Error(r.status);
            return r.json();
        });
    }

    function poll() {
        if (done) return;
        call('GET').then(function (r) {
            if (done) return;
            show(r.state, r.left);
            if (r.state === 'paid') { done = true; location.replace(r.next); }
        }).catch(function () { if (!done) show('offline'); }).then(function () { if (!done) setTimeout(poll, 3000); });
    }

    // The next poll says what really happened. Until then staff can still leave.
    function failed() { if (!done) { text.textContent = data.text.failed; back.hidden = false; } }

    cancel.onclick = function () {
        cancel.disabled = true;
        call('POST').then(function (r) {
            if (r.cancelled) { done = true; show('cancelled'); }
            else failed();
        }).catch(failed).then(function () { cancel.disabled = false; });
    };
    // Back to the till's payment page, which holds the cashier's sign-in.
    back.onclick = function () {
        if (!warned && (shown === 'detected' || shown === 'underpaid')) {
            warned = true;
            text.textContent = data.text.leave;
            return;
        }
        if (shown === 'late') {
            // Until this is noted, choosing Zcash again brings this message back.
            back.disabled = true;
            call('POST', '&read=' + left).then(function (r) {
                if (!r.read) throw new Error();
                history.back();
            }).catch(function () { text.textContent = data.text.retry; }).then(function () { back.disabled = false; });
            return;
        }
        history.back();
    };
    poll();
})();
</script>
</body>
</html>
