/**
 * Varnish panel on the settings screen: shows the status and wires the Test and Flush buttons.
 *
 * Everything the server sends back is put on the page with .text(), never as markup.
 */

/* global aceredis_admin */

const ROUTE = 'ace-redis-cache/v1/varnish/';

/**
 * @param {jQuery} $ jQuery.
 */
export function initVarnishPanel($) {
    const $panel = $('#ace-redis-varnish-panel');
    if (!$panel.length || typeof aceredis_admin === 'undefined') {
        return;
    }

    const $status = $('#ace-redis-varnish-status');
    const $result = $('#ace-redis-varnish-result');
    const $buttons = $('#ace-redis-varnish-test, #ace-redis-varnish-flush');
    const working = $panel.data('working') || 'Working...';
    const failed = $panel.data('failed') || 'The request failed.';

    // One paragraph per line of plain text.
    const show = ($target, lines) => {
        $target.empty();
        (Array.isArray(lines) ? lines : [lines]).forEach((line) => {
            if (typeof line === 'string' && line !== '') {
                $target.append($('<p>').text(line));
            }
        });
    };

    const call = (path, type) => $.ajax({
        url: aceredis_admin.rest_url + ROUTE + path,
        type,
        data: type === 'POST' ? { nonce: aceredis_admin.nonce } : {},
        beforeSend: (xhr) => xhr.setRequestHeader('X-WP-Nonce', aceredis_admin.rest_nonce)
    });

    const loadStatus = () => call('status', 'GET')
        .done((response) => show($status, response && response.lines ? response.lines : []))
        .fail(() => show($status, failed));

    const run = (path) => {
        $buttons.prop('disabled', true);
        show($result, working);
        call(path, 'POST')
            .done((response) => show($result, response && response.lines ? response.lines : failed))
            .fail(() => show($result, failed))
            .always(() => {
                $buttons.prop('disabled', false);
                loadStatus();
            });
    };

    $('#ace-redis-varnish-test').on('click', (e) => {
        e.preventDefault();
        run('test');
    });

    $('#ace-redis-varnish-flush').on('click', (e) => {
        e.preventDefault();
        const question = $panel.data('confirm');
        if (question && !window.confirm(question)) {
            return;
        }
        run('flush');
    });

    loadStatus();
}

export default initVarnishPanel;
