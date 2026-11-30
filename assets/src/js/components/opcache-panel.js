/**
 * OPcache panel on the Diagnostics tab: figures, plain advice, flush and warm.
 * Markup comes from OpcacheHelper::render_panel(). Everything is written with .text().
 */

const API = 'ace-redis-cache/v1/';
const LEVEL_LABELS = { good: 'Good', recommended: 'Recommended', critical: 'Critical' };
const MAX_WARM_ROUNDS = 200;

function megabytes(bytes) {
    return (Math.round((Number(bytes) || 0) / 1048576 * 10) / 10) + ' MB';
}

function percent(value) {
    return (Number(value) || 0) + '%';
}

export function initOpcachePanel($) {
    const $panel = $('#ace-redis-opcache-panel');
    if (!$panel.length || String($panel.data('enabled')) !== '1' || typeof aceredis_admin === 'undefined') {
        return;
    }
    const $results = $('#ace-redis-opcache-results');
    const $message = $('#ace-redis-opcache-message');
    const $buttons = $panel.find('button');

    const say = (text) => $message.text(text);
    const busy = (on) => {
        $buttons.prop('disabled', on);
        $results.attr('aria-busy', on ? 'true' : 'false');
    };
    const request = (method, route, data) => $.ajax({
        url: aceredis_admin.rest_url + API + route,
        type: method,
        data: data || {},
        beforeSend: (xhr) => xhr.setRequestHeader('X-WP-Nonce', aceredis_admin.rest_nonce)
    });
    const failure = (xhr, fallback) => {
        const reply = xhr && xhr.responseJSON;
        return reply && typeof reply.message === 'string' && reply.message ? reply.message : fallback;
    };

    const row = ($list, label, value) => {
        $list.append($('<dt>').text(label)).append($('<dd>').text(value));
    };

    const render = (health, warm) => {
        $results.empty();
        const $list = $('<dl class="ace-redis-opcache-figures">');
        if (!health.enabled) {
            let state = 'Off';
            if (!health.available) {
                state = 'Not installed';
            } else if (health.restricted) {
                state = 'Hidden from this site';
            }
            row($list, 'OPcache', state);
        } else {
            const m = health.memory;
            const s = health.scripts;
            const i = health.interned;
            const r = health.restarts;
            row($list, 'OPcache', health.cache_full ? 'On, and full' : 'On');
            row($list, 'Memory used', megabytes(m.used) + ' of ' + megabytes(m.total) + ' (' + percent(m.used_percent) + ')');
            row($list, 'Memory free', megabytes(m.free) + ' (' + percent(m.free_percent) + ')');
            row($list, 'Memory wasted', megabytes(m.wasted) + ' (' + percent(m.wasted_percent) + ')');
            row($list, 'Cached files', s.cached + ' scripts, ' + s.keys + ' of ' + s.max + ' keys (' + percent(s.percent) + ')');
            row($list, 'Interned strings', megabytes(i.used) + ' of ' + megabytes(i.total) + ' (' + percent(i.percent) + ')');
            row($list, 'Hit rate', percent(health.hit_rate));
            row($list, 'Restarts', r.oom + ' out of memory, ' + r.hash + ' file limit, ' + r.manual + ' manual');
            row($list, 'File changes', health.validate_timestamps
                ? 'Noticed automatically (checked every ' + health.revalidate_freq + ' seconds)'
                : 'Not checked: flush after code changes');
            row($list, 'JIT', health.jit && health.jit.enabled ? 'On' : 'Off');
        }
        if (warm && typeof warm.total !== 'undefined' && warm.total > 0) {
            row($list, 'Last warm', warm.offset + ' of ' + warm.total + ' files, ' + warm.compiled + ' compiled' + (warm.done ? '' : ' (still running)'));
        }
        $results.append($list);

        const $advice = $('<ul class="ace-redis-opcache-advice">');
        (health.advice || []).forEach((item) => {
            const level = LEVEL_LABELS[item.level] ? item.level : 'recommended';
            $('<li>')
                .addClass('ace-redis-opcache-advice-' + level)
                .append($('<strong>').text(LEVEL_LABELS[level] + ': '))
                .append($('<span>').text(String(item.message || '')))
                .appendTo($advice);
        });
        $results.append($advice);
    };

    const load = (quiet) => {
        busy(true);
        return request('GET', 'opcache/health')
            .done((reply) => {
                if (reply && reply.success && reply.data) {
                    render(reply.data, reply.warm || null);
                    if (!quiet) {
                        say('Figures refreshed.');
                    }
                } else {
                    say('OPcache figures could not be read.');
                }
            })
            .fail((xhr) => say(failure(xhr, 'OPcache figures could not be read.')))
            .always(() => busy(false));
    };

    const warm = (round) => {
        request('POST', 'opcache/warm', { nonce: aceredis_admin.nonce })
            .done((reply) => {
                const state = reply && reply.warm;
                if (!reply || !reply.success || !state) {
                    say('The warm could not be started.');
                    busy(false);
                    return;
                }
                say('Warming: ' + state.offset + ' of ' + state.total + ' files, ' + state.compiled + ' compiled, ' + state.skipped + ' already cached.');
                if (!state.done && round < MAX_WARM_ROUNDS) {
                    window.setTimeout(() => warm(round + 1), 250);
                    return;
                }
                say(state.done
                    ? 'Warm finished: ' + state.compiled + ' files compiled, ' + state.skipped + ' already cached' + (state.failed ? ', ' + state.failed + ' could not be compiled' : '') + '.'
                    : 'The warm carries on in the background.');
                load(true);
            })
            .fail((xhr) => {
                say(failure(xhr, 'The warm could not be started.'));
                busy(false);
            });
    };

    $('#ace-redis-opcache-refresh').on('click', (e) => {
        e.preventDefault();
        load(false);
    });

    $('#ace-redis-opcache-flush').on('click', (e) => {
        e.preventDefault();
        busy(true);
        say('Flushing.');
        request('POST', 'opcache-reset', { nonce: aceredis_admin.nonce })
            .done((reply) => {
                say(reply && reply.success ? 'This site\'s cached code was flushed.' : 'The flush did not complete.');
                load(true);
            })
            .fail((xhr) => {
                say(failure(xhr, 'The flush did not complete.'));
                busy(false);
            });
    });

    $('#ace-redis-opcache-warm').on('click', (e) => {
        e.preventDefault();
        busy(true);
        say('Starting the warm.');
        warm(1);
    });

    load(true);
}
