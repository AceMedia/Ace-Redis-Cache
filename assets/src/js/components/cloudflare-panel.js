/**
 * Cloudflare panel: shows the last purge and test results and wires the Test button.
 * Everything from the server is written with .text(), never as markup.
 */

/* global aceredis_admin */

const ROUTE = 'ace-redis-cache/v1/cloudflare/';

function when(seconds) {
    if (!seconds) {
        return '';
    }
    try {
        return new Date(seconds * 1000).toLocaleString();
    } catch (e) {
        return '';
    }
}

function line($, text, className) {
    return $('<p></p>').addClass(className || 'description').text(text);
}

function render($, $box, status, notice) {
    $box.empty();
    if (notice) {
        $box.append(line($, notice.text, notice.ok ? 'ace-redis-cloudflare-ok' : 'ace-redis-cloudflare-error'));
    }
    if (!status) {
        return;
    }
    if (!status.enabled) {
        $box.append(line($, 'Switched off: nothing is sent to Cloudflare.'));
    } else if (!status.active) {
        $box.append(line($, 'Switched on, but a token and a zone ID are both needed before anything is sent.'));
    } else {
        $box.append(line($, 'Switched on for zone ' + status.zone_id + ', token ' + status.token + '.'));
    }
    if (status.last_purge) {
        const purge = status.last_purge;
        const at = when(purge.time);
        $box.append(line($, 'Last purge' + (at ? ' (' + at + ')' : '') + ': ' + (purge.summary || (purge.ok ? 'succeeded.' : 'failed.'))));
    } else if (status.active) {
        $box.append(line($, 'No purge has been sent yet.'));
    }
    if (!notice && status.last_test) {
        const test = status.last_test;
        const at = when(test.time);
        $box.append(line($, 'Last test' + (at ? ' (' + at + ')' : '') + ': ' + (test.message || '')));
    }
}

function request($, path, type) {
    return $.ajax({
        url: aceredis_admin.rest_url + ROUTE + path,
        type: type,
        data: type === 'POST' ? { nonce: aceredis_admin.nonce } : {},
        beforeSend: (xhr) => xhr.setRequestHeader('X-WP-Nonce', aceredis_admin.rest_nonce)
    });
}

export function initCloudflarePanel($) {
    const $box = $('#ace-redis-cloudflare-status');
    const $button = $('#ace-redis-cloudflare-test');
    if (!$box.length || typeof aceredis_admin === 'undefined') {
        return;
    }
    let status = null;

    request($, 'status', 'GET')
        .done((response) => {
            status = response && response.success === true ? response.data : null;
            render($, $box, status, null);
        })
        .fail(() => render($, $box, null, { ok: false, text: 'Could not load the Cloudflare status.' }));

    $button.on('click', (e) => {
        e.preventDefault();
        $button.prop('disabled', true);
        render($, $box, status, { ok: true, text: 'Testing…' });
        request($, 'test', 'POST')
            .done((response) => {
                if (response && response.status) {
                    status = response.status;
                }
                const data = response && response.data ? response.data : null;
                render($, $box, status, {
                    ok: !!(data && data.ok),
                    text: data && data.message ? data.message : 'The test did not return a result.'
                });
            })
            .fail(() => render($, $box, status, { ok: false, text: 'The test could not be run. Reload the page and try again.' }))
            .always(() => $button.prop('disabled', false));
    });
}

export default initCloudflarePanel;
