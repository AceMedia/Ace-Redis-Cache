/**
 * Redis health panel on the Diagnostics tab.
 *
 * Loads the figures from the REST route, writes them out as text and keeps asking for the
 * site key count until the background scan has finished.
 */

const ROUTE = 'ace-redis-cache/v1/redis-health';
const POLL_DELAY = 400;
const POLL_LIMIT = 600;

function formatBytes(bytes) {
    const value = Number(bytes) || 0;
    if (value < 1024) {
        return value + ' B';
    }
    const units = ['KB', 'MB', 'GB', 'TB'];
    let size = value / 1024;
    let unit = 0;
    while (size >= 1024 && unit < units.length - 1) {
        size /= 1024;
        unit++;
    }
    return size.toFixed(size >= 100 ? 0 : 1) + ' ' + units[unit];
}

function formatNumber(value) {
    return (Number(value) || 0).toLocaleString('en-GB');
}

function formatRatio(part) {
    if (!part || part.ratio === null || typeof part.ratio === 'undefined') {
        return '';
    }
    return part.ratio + '% (' + formatNumber(part.hits) + ' hits, ' + formatNumber(part.misses) + ' misses)';
}

const LEVEL_LABELS = {
    good: 'Good',
    info: 'Note',
    recommended: 'Recommended',
    critical: 'Critical',
};

export function initRedisHealth($) {
    const $panel = $('#ace-redis-health-panel');
    const $results = $('#ace-redis-health-results');
    if (!$panel.length || !$results.length || typeof aceredis_admin === 'undefined') {
        return;
    }

    let pollTimer = null;
    let polls = 0;
    let generation = 0;

    const request = (data) => $.ajax({
        url: aceredis_admin.rest_url + ROUTE,
        type: 'GET',
        data: data || {},
        beforeSend: (xhr) => xhr.setRequestHeader('X-WP-Nonce', aceredis_admin.rest_nonce),
    });

    const row = (label, value, note) => {
        const $row = $('<p>');
        $('<strong>').text(label + ': ').appendTo($row);
        $('<span>').text(value).appendTo($row);
        if (note) {
            $row.append(document.createTextNode(' '));
            $('<span>').addClass('description').text(note).appendTo($row);
        }
        return $row;
    };

    const siteKeysText = (keys) => {
        if (!keys || !keys.available) {
            return (keys && keys.message) || 'Not available.';
        }
        let text = formatNumber(keys.pages) + ' pages';
        if (keys.minified) {
            text += ', ' + formatNumber(keys.minified) + ' minified copies';
        }
        return keys.running ? text + ' so far, still counting' : text;
    };

    const stopPolling = () => {
        if (pollTimer) {
            clearTimeout(pollTimer);
            pollTimer = null;
        }
    };

    const pollKeys = (mine) => {
        stopPolling();
        if (polls >= POLL_LIMIT) {
            return;
        }
        pollTimer = setTimeout(() => {
            polls++;
            request({ part: 'keys' }).done((response) => {
                if (mine !== generation) {
                    return;
                }
                const keys = response && response.site_keys;
                $results.find('.ace-redis-health-site-keys').text(siteKeysText(keys));
                if (keys && keys.available && keys.running) {
                    pollKeys(mine);
                }
            });
        }, POLL_DELAY);
    };

    const render = (data, mine) => {
        $results.empty();

        if (!data || typeof data !== 'object') {
            $('<p>').text('The Redis health figures could not be loaded.').appendTo($results);
            return;
        }
        if (!data.available && data.message) {
            $('<p>').text(data.message).appendTo($results);
        }

        const hit = data.hit_ratio || {};
        row('Redis hit ratio', hit.available ? (formatRatio(hit) || 'No requests counted yet') : 'Not available', hit.message).appendTo($results);

        const page = data.page_hit_ratio || {};
        const pageValue = page.available ? (formatRatio(page) || 'Nothing counted yet') : 'Not available';
        const pageNote = page.available && page.ratio !== null ? 'This site, today and yesterday.' : page.message;
        row('Page cache hit ratio', pageValue, pageNote).appendTo($results);

        const object = data.object_cache || {};
        row('Object cache hit ratio', object.available ? (formatRatio(object) || 'Nothing counted yet') : 'Not available', object.message).appendTo($results);

        const memory = data.memory || {};
        let memoryValue = 'Not available';
        if (memory.available) {
            memoryValue = memory.limited
                ? formatBytes(memory.used) + ' of ' + formatBytes(memory.max) + ' (' + memory.percent + '%)'
                : formatBytes(memory.used) + ', no limit set';
        }
        row('Memory', memoryValue, memory.message).appendTo($results);

        const evictions = data.evictions || {};
        let evictedValue = 'Not available';
        let evictedNote = evictions.message;
        if (evictions.available) {
            evictedValue = formatNumber(evictions.evicted_keys);
            if (evictions.rising) {
                evictedNote = 'Up by ' + formatNumber(evictions.delta) + ' since the last reading.';
            }
            row('Evicted keys', evictedValue, evictedNote).appendTo($results);
            row('Expired keys', formatNumber(evictions.expired_keys), '').appendTo($results);
        } else {
            row('Evicted keys', evictedValue, evictedNote).appendTo($results);
        }

        const policy = data.policy || {};
        row('Eviction policy', policy.available ? policy.name : 'Not available', policy.available ? '' : policy.message).appendTo($results);

        const keys = data.site_keys || {};
        const $keys = row("This site's page keys", '', '');
        $keys.find('span').first().addClass('ace-redis-health-site-keys').text(siteKeysText(keys));
        $keys.appendTo($results);

        const advice = Array.isArray(data.advice) ? data.advice : [];
        if (advice.length) {
            const $list = $('<ul>').addClass('ace-redis-health-advice');
            advice.forEach((item) => {
                if (!item || !item.message) {
                    return;
                }
                const level = Object.prototype.hasOwnProperty.call(LEVEL_LABELS, item.level) ? item.level : 'info';
                const $item = $('<li>').addClass('ace-redis-health-' + level);
                $('<strong>').text(LEVEL_LABELS[level] + ': ').appendTo($item);
                $('<span>').text(item.message).appendTo($item);
                $item.appendTo($list);
            });
            $list.appendTo($results);
        }

        if (keys.available && keys.running) {
            pollKeys(mine);
        }
    };

    const load = (recount) => {
        const mine = ++generation;
        polls = 0;
        stopPolling();
        $results.empty();
        $('<p>').text('Loading Redis health figures.').appendTo($results);
        $('#ace-redis-health-refresh').prop('disabled', true);
        request(recount ? { recount: 1 } : {})
            .done((response) => {
                if (mine === generation) {
                    render(response, mine);
                }
            })
            .fail(() => {
                if (mine === generation) {
                    $results.empty();
                    $('<p>').text('The Redis health figures could not be loaded. Reload the page and try again.').appendTo($results);
                }
            })
            .always(() => {
                if (mine === generation) {
                    $('#ace-redis-health-refresh').prop('disabled', false);
                }
            });
    };

    $('#ace-redis-health-refresh').on('click', (e) => {
        e.preventDefault();
        load(true);
    });

    load(false);
}

export default initRedisHealth;
