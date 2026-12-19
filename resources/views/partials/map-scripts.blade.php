<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
<script>
// Navigation
let currentIndex  = -1;
let currentFilter = 'all';

function getVisibleRows() {
    return Array.from(document.querySelectorAll('#itemsList .map-item-row:not(.d-none)'));
}

function updateNavLabel() {
    const rows = getVisibleRows();
    const el   = document.getElementById('navLabel');
    if (el) el.textContent = currentIndex >= 0 ? `${currentIndex + 1} / ${rows.length}` : `— / ${rows.length}`;
}

function navigateTo(index) {
    const rows = getVisibleRows();
    if (rows.length === 0) return;
    if (index < 0) index = rows.length - 1;
    if (index >= rows.length) index = 0;
    currentIndex = index;
    const row = rows[currentIndex];
    document.querySelectorAll('.map-item-row').forEach(r => r.classList.remove('active'));
    row.classList.add('active');
    row.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
    const lat = row.dataset.lat, lon = row.dataset.lon;
    if (lat && lon) { map.panTo([lat, lon], { animate: true }); if (markers[row.dataset.id]) markers[row.dataset.id].openPopup(); }
    updateNavLabel();
}

document.getElementById('btnPrev')?.addEventListener('click', () => navigateTo(currentIndex - 1));
document.getElementById('btnNext')?.addEventListener('click', () => navigateTo(currentIndex + 1));

document.addEventListener('keydown', function(e) {
    if (document.getElementById('specimenModal')?.classList.contains('show')) return;
    if (e.key === 'ArrowRight' || e.key === 'ArrowDown') { e.preventDefault(); navigateTo(currentIndex + 1); }
    if (e.key === 'ArrowLeft'  || e.key === 'ArrowUp')   { e.preventDefault(); navigateTo(currentIndex - 1); }
});

// Row clicks via event delegation
document.getElementById('itemsList').addEventListener('click', function(e) {
    const row = e.target.closest('.map-item-row');
    if (!row || e.target.closest('button, a')) return;
    const lat = row.dataset.lat, lon = row.dataset.lon;
    if (!lat || !lon) return;
    document.querySelectorAll('.map-item-row').forEach(r => r.classList.remove('active'));
    row.classList.add('active');
    map.panTo([lat, lon], { animate: true });
    if (markers[row.dataset.id]) markers[row.dataset.id].openPopup();
    currentIndex = getVisibleRows().indexOf(row);
    updateNavLabel();
});

// Filters
function applyFilter(filter) {
    currentFilter = filter;
    document.querySelectorAll('#filterButtons button').forEach(b => b.classList.toggle('active', b.dataset.filter === filter));
    document.querySelectorAll('#itemsList .map-item-row').forEach(row => {
        row.classList.toggle('d-none', filter !== 'all' && row.dataset.type !== filter);
    });
    // Also hide/show expedition headers (people view)
    document.querySelectorAll('#itemsList .exp-header').forEach(hdr => {
        if (filter === 'all') { hdr.classList.remove('d-none'); return; }
        const expIndex = hdr.dataset.expIndex;
        const hasVisible = document.querySelector(
            `#itemsList .map-item-row[data-exp-index="${expIndex}"][data-type="${filter}"]:not(.d-none)`
        );
        hdr.classList.toggle('d-none', !hasVisible);
    });
    Object.keys(markers).forEach(id => {
        const row = document.getElementById(`item-${id}`);
        if (!row) return;
        const show = filter === 'all' || row.dataset.type === filter;
        show ? markers[id].addTo(map) : markers[id].remove();
    });
    currentIndex = -1;
    updateNavLabel();
}

document.querySelectorAll('#filterButtons button').forEach(btn => {
    btn.addEventListener('click', function() { applyFilter(this.dataset.filter); });
});

// ── Coordinate uncertainty radius ───────────────────────────────────────────
// One circle per distinct (coordinate, radius, colour): specimens that share
// exactly the same location AND radius draw the circle once — stacking dozens of
// identical translucent fills is what turned the map solid. They still get their
// own pin (see OverlapGroups below). Coordinates arrive from the API as strings
// ("-8.9067790"), so everything is converted with Number() before any arithmetic.
const UncertaintyRadius = (() => {
    const drawn = new Set();
    const layer = L.layerGroup();
    let visible = true;
    let controlAdded = false;

    function addControl() {
        if (controlAdded) return;
        controlAdded = true;
        const ctl = L.control({ position: 'topright' });
        ctl.onAdd = () => {
            const div = L.DomUtil.create('div', 'leaflet-bar');
            div.style.cssText = 'background:#fff;padding:4px 8px;font-size:12px;line-height:1.4;';
            div.innerHTML = '<label style="margin:0;cursor:pointer;"><input type="checkbox" checked style="vertical-align:middle;margin-right:4px;">Show uncertainty radii</label>';
            L.DomEvent.disableClickPropagation(div);
            div.querySelector('input').addEventListener('change', e => {
                visible = e.target.checked;
                if (visible) { layer.addTo(map); layer.eachLayer(c => c.bringToBack()); }
                else layer.remove();
            });
            return div;
        };
        ctl.addTo(map);
    }

    return {
        add(item, color, renderer) {
            const lat = Number(item.lat), lon = Number(item.lon), r = Number(item.coord_uncertainty_m);
            if (!isFinite(lat) || !isFinite(lon) || !(r > 0)) return;
            const key = `${lat.toFixed(6)},${lon.toFixed(6)},${r},${color}`;
            if (drawn.has(key)) return;
            drawn.add(key);
            if (visible && !map.hasLayer(layer)) layer.addTo(map);
            L.circle([lat, lon], {
                renderer, radius: r, color, weight: 1, fillColor: color, fillOpacity: 0.08, interactive: false,
            }).addTo(layer);
            addControl();
        },
    };
})();

// ── Specimens at exactly the same coordinates ───────────────────────────────
// Their pins sit on top of each other, so only one could ever be clicked. A
// numbered badge marks such a spot; clicking it (or any pin there, or opening
// one from the list) spreads the group out in a spiral with a thin leg to each
// pin, so every specimen can be clicked individually. Click the badge again,
// click the map, press Esc or zoom to put them back.
const OverlapGroups = (() => {
    const groups = new Map();
    let open = null;
    let ignoreMapClick = false;
    let wired = false;

    function wire() {
        if (wired) return;
        wired = true;
        const pane = map.createPane('spiderLegs');   // below the pins, above the tiles
        pane.style.zIndex = 390;
        map.on('click', () => { if (!ignoreMapClick) collapse(); });
        map.on('zoomstart', collapse);
        document.addEventListener('keydown', e => { if (e.key === 'Escape') collapse(); });
    }

    function swallowMapClick() {
        // Path markers let clicks bubble up to the map; don't treat that as "click on empty map".
        ignoreMapClick = true;
        setTimeout(() => { ignoreMapClick = false; }, 0);
    }

    function expand(g) {
        if (open === g) return;
        collapse();
        const c = map.latLngToLayerPoint([g.lat, g.lon]);
        const legs = L.layerGroup();
        g.members.forEach((m, i) => {
            const rad = 22 + 8.8 * Math.sqrt(i), ang = i * 2.399963;      // Fermat spiral, ~16px apart (pins are ~15px with their outline)
            const ll = map.layerPointToLatLng(L.point(c.x + rad * Math.cos(ang), c.y + rad * Math.sin(ang)));
            m.setLatLng(ll);
            L.polyline([[g.lat, g.lon], ll], { pane: 'spiderLegs', color: '#6c757d', weight: 1, opacity: 0.6, interactive: false }).addTo(legs);
        });
        legs.addTo(map);
        g.legs = legs;
        open = g;
    }

    function collapse() {
        if (!open) return;
        const g = open;
        open = null;
        g.members.forEach(m => m.setLatLng([g.lat, g.lon]));
        g.legs.remove();
        g.legs = null;
    }

    return {
        add(marker, item, color) {
            const lat = Number(item.lat), lon = Number(item.lon);
            if (!isFinite(lat) || !isFinite(lon)) return;
            wire();
            const key = `${lat.toFixed(6)},${lon.toFixed(6)}`;
            let g = groups.get(key);
            if (!g) { g = { lat, lon, color, members: [], badge: null, legs: null }; groups.set(key, g); }
            g.members.push(marker);

            marker.on('click', () => { swallowMapClick(); if (g.members.length > 1) expand(g); });
            // also when opened from the list / arrow keys: show which pin it is among its neighbours
            marker.on('popupopen', () => { if (g.members.length > 1) expand(g); });
        },

        // Call once after all specimens were added: put a count badge on every spot with several.
        finish() {
            groups.forEach(g => {
                const n = g.members.length;
                if (n < 2 || g.badge) return;
                // Kept small so badges don't hide the route line: sized by the number of digits.
                const digits = String(n).length;
                const size   = digits === 1 ? 15 : digits === 2 ? 18 : 22;
                const font   = digits < 3 ? 9 : 8;
                g.badge = L.marker([g.lat, g.lon], {
                    keyboard: false,
                    title: `${n} specimens at this exact location — click to spread them out`,
                    icon: L.divIcon({
                        className: '', iconSize: [size, size], iconAnchor: [size / 2, size / 2],
                        html: `<div style="width:${size}px;height:${size}px;box-sizing:border-box;border-radius:50%;background:${g.color};border:1.5px solid #fff;box-shadow:0 0 2px rgba(0,0,0,.5);opacity:.92;color:#fff;font:700 ${font}px/${size - 3}px sans-serif;text-align:center;cursor:pointer;">${n}</div>`,
                    }),
                }).addTo(map);
                g.badge.on('click', () => { swallowMapClick(); open === g ? collapse() : expand(g); });
            });
        },
    };
})();

// ── Pin balloon ─────────────────────────────────────────────────────────────
// Built when the balloon opens. `extra` is an optional line under the name.
// Uses loadAndShowModal() from the page and openGeoreference() from the
// specimen modal.
function mapPopupHtml(item, extra = '') {
    const esc = s => String(s ?? '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    const short = (s, n) => s.length > n ? s.slice(0, n - 1).trimEnd() + '…' : s;
    const line = html => html ? `<div style="font-size:12px;line-height:1.35;margin-top:3px;">${html}</div>` : '';
    const muted = text => `<span style="color:#6c757d">${text}</span>`;

    const specimen = item.type !== 'point';
    const thumb = specimen ? item.specimen_image : item.image;
    // publishers pad verbatim localities with runs of empty parts ("; ; ; ;")
    const place = String(item.verbatim_locality || item.locality || '').replace(/(\s*;\s*)+/g, '; ').replace(/^; |; $/g, '');
    const institution = [item.institution_code, item.collection_code].filter(Boolean).join(' / ');

    let coords = '';
    const lat = Number(item.lat);
    let lon = Number(item.lon);
    if (item.lat && item.lon && isFinite(lat) && isFinite(lon)) {
        if (lon > 180) lon -= 360;      // Antimeridian draws western points past 180°
        const r = Number(item.coord_uncertainty_m);
        const source = { georeference: 'georeference.it', gbif: 'GBIF', bionomia: 'Bionomia' }[item.coord_source];
        coords = `${lat.toFixed(5)}, ${lon.toFixed(5)}`
            + (r > 0 ? ' ' + muted('±' + (r >= 1000 ? (r / 1000).toFixed(1) + ' km' : Math.round(r) + ' m')) : '')
            + (source ? ' ' + muted(`(${source})`) : '');
    }

    const links = [];
    if (specimen) links.push(`<a href="#" onclick="loadAndShowModal(${Number(item.id)});return false;">🔍 Details</a>`);
    const gbif = String(item.gbif_id ?? '').replace(/\D/g, '');
    if (gbif) {
        links.push(`<a href="https://www.gbif.org/occurrence/${gbif}" target="_blank" rel="noopener">GBIF ↗</a>`);
        links.push(`<a href="https://georeference.it/georef?gbif=${gbif}" target="_blank" rel="noopener" onclick="openGeoreference('${gbif}');return false;">Georeference</a>`);
    }

    return (thumb ? `<img src="${esc(thumb)}" style="width:100%;max-height:110px;object-fit:contain;background:#f8f9fa;border-radius:4px;margin-bottom:6px;" onerror="this.style.display='none'">` : '')
        + `<strong>${esc(item.name || '—')}</strong>`
        + line(extra)
        + line(esc(item.date_label || ''))
        + line(item.recorded_by ? '👤 ' + esc(item.recorded_by) : '')
        + line(place ? '📍 ' + esc(short(place, 120)) : '')
        + line(!specimen && item.description ? muted(esc(short(String(item.description), 120))) : '')
        + line(coords)
        + line(institution ? muted(esc(institution)) : '')
        + (links.length ? `<div style="display:flex;gap:10px;flex-wrap:wrap;font-size:12px;margin-top:6px;border-top:1px solid #eee;padding-top:6px;">${links.join('')}</div>` : '');
}

// ── Full page map ───────────────────────────────────────────────────────────
// A button under the zoom buttons makes the map fill the window, and back again
// (Esc too). Done with CSS rather than the browser's Fullscreen API, which iPhones
// do not offer and which would hide the specimen window opened from a balloon.
// The main map (#map) of a page that includes this script gets it, not the small one
// in the specimen window.
L.Map.addInitHook(function () {
    const map = this, el = map.getContainer();
    if (el.id !== 'map') return;
    let button, scrolled = 0;
    const isFull = () => el.classList.contains('map-full');

    function label() {
        button.innerHTML = `<i class="bi bi-${isFull() ? 'fullscreen-exit' : 'arrows-fullscreen'}"></i>`;
        button.title = isFull() ? 'Exit full screen (Esc)' : 'Full screen';
        button.setAttribute('aria-label', button.title);
    }

    function set(full) {
        if (full === isFull()) return;
        if (full) scrolled = window.scrollY;
        el.classList.toggle('map-full', full);
        document.body.style.overflow = full ? 'hidden' : '';
        label();
        map.invalidateSize({ animate: false });
        // picking a pin scrolls the list underneath: go back to where the reader was
        if (!full) window.scrollTo({ top: scrolled, behavior: 'instant' });
    }

    const ctl = L.control({ position: 'topleft' });
    ctl.onAdd = () => {
        const div = L.DomUtil.create('div', 'leaflet-bar');
        button = L.DomUtil.create('a', 'map-full-toggle', div);
        button.href = '#';
        button.setAttribute('role', 'button');
        label();
        L.DomEvent.disableClickPropagation(div);
        L.DomEvent.on(button, 'click', e => { L.DomEvent.preventDefault(e); set(!isFull()); });
        return div;
    };
    ctl.addTo(map);

    // Capture phase: to see that a window is open before the same Esc closes it
    document.addEventListener('keydown', e => {
        if (e.key === 'Escape' && isFull() && !document.querySelector('.modal.show')) set(false);
    }, true);
});

// ── Antimeridian ────────────────────────────────────────────────────────────
// Longitudes are -180..180, so specimens collected either side of 180° (e.g. New
// Zealand at 172°E and the Chatham Islands at 176°W, only ~8° apart) land on
// opposite edges of the map, a whole world apart. When the points straddle the
// antimeridian we move the western ones into a continuous frame (-176 → 184);
// Leaflet draws longitudes beyond 180 without trouble. The frame starts right
// after the widest empty gap of longitudes, and nothing is touched unless that
// makes the data clearly more compact. Call once, before drawing anything.
const Antimeridian = {
    normalize(items) {
        const rows = items.filter(i => i.lat !== null && i.lat !== '' && isFinite(Number(i.lon)) && i.lon !== null && i.lon !== '');
        if (rows.length < 2) return;

        const lons = [...new Set(rows.map(i => Number(i.lon)))].sort((a, b) => a - b);
        if (lons.length < 2) return;
        const defaultSpan = lons[lons.length - 1] - lons[0];
        if (defaultSpan <= 180) return;                         // nothing straddles the antimeridian

        // Widest gap between neighbouring longitudes, including the wrap-around one.
        let gapAt = lons.length - 1, widest = lons[0] + 360 - lons[lons.length - 1];
        for (let k = 0; k < lons.length - 1; k++) {
            if (lons[k + 1] - lons[k] > widest) { widest = lons[k + 1] - lons[k]; gapAt = k; }
        }
        const start = lons[(gapAt + 1) % lons.length];          // first longitude after the gap
        const shiftedSpan = 360 - widest;
        if (shiftedSpan > 180 || shiftedSpan > defaultSpan - 20) return;   // not clearly better: leave as is

        items.forEach(i => {
            if (i.lat === null || i.lat === '' || i.lon === null || i.lon === '') return;
            const lon = Number(i.lon);
            if (isFinite(lon) && lon < start) i.lon = lon + 360;
        });
    },
};

// ── Route lines ─────────────────────────────────────────────────────────────
// A line joins the places of a journey in the order of their dates. To keep it
// readable:
//  - specimens join only when they carry a full date (1 January is left out: it
//    is usually a bare year written as a date);
//  - a day's specimens are one vertex, at the most central of their places, not
//    at an average that may be nowhere;
//  - a jump nobody is likely to have made is drawn dashed: still there to see,
//    and to correct, but not read as part of the route.
// Entries are { lat, lon, date, type }, in any order.
const RouteLine = (() => {
    const JUMP_KM = 300, JUMP_KM_PER_DAY = 150;

    const km = (a, b) => {
        const p = Math.PI / 180;
        const h = Math.sin((b.lat - a.lat) * p / 2) ** 2
            + Math.cos(a.lat * p) * Math.cos(b.lat * p) * Math.sin((b.lon - a.lon) * p / 2) ** 2;
        return 12742 * Math.asin(Math.min(1, Math.sqrt(h)));
    };

    function fullDay(label) {
        const m = /^\d{4}-(\d\d)-(\d\d)(?!\d)/.exec(label || '');
        return !!m && !(m[1] === '01' && m[2] === '01');
    }

    // The place among a day's places that is closest to all the others
    function central(points) {
        const places = new Map();
        points.forEach(p => {
            const key = `${p.lat},${p.lon}`;
            if (!places.has(key)) places.set(key, { ...p, n: 0 });
            places.get(key).n++;
        });
        let best = null, least = Infinity;
        for (const a of places.values()) {
            let total = 0;
            for (const b of places.values()) total += km(a, b) * b.n;
            if (total < least - 1e-9 || (Math.abs(total - least) <= 1e-9 && a.n > best.n)) { least = total; best = a; }
        }
        return best;
    }

    // Like the server's sort key: a missing month or day sorts after the known ones
    function sortKey(date) {
        const m = /^(\d{4})(?:-(\d\d))?(?:-(\d\d))?/.exec(date || '');
        return m ? `${m[1]}-${m[2] || '99'}-${m[3] || '99'}` : '9999-99-99';
    }

    function vertices(entries) {
        // a stable sort: entries of the same date keep the order they came in
        const rows = entries.map(e => ({ lat: Number(e.lat), lon: Number(e.lon), date: e.date, type: e.type }))
            .sort((a, b) => sortKey(a.date).localeCompare(sortKey(b.date)));
        const out = [];
        for (let i = 0; i < rows.length;) {
            let j = i;
            if (rows[i].date && rows[i].type !== 'point') {
                while (j + 1 < rows.length && rows[j + 1].date === rows[i].date && rows[j + 1].type !== 'point') j++;
            }
            const v = j > i ? central(rows.slice(i, j + 1)) : rows[i];
            const prev = out[out.length - 1];
            if (!prev || Math.abs(prev.lat - v.lat) > 1e-6 || Math.abs(prev.lon - v.lon) > 1e-6) out.push(v);
            i = j + 1;
        }
        return out;
    }

    function isJump(a, b) {
        if (a.type === 'point' || b.type === 'point') return false;     // the itinerary is curated: sea voyages are real
        const dist = km(a, b);
        if (dist <= JUMP_KM) return false;
        const days = Math.max(1, Math.abs(Date.parse(b.date.slice(0, 10)) - Date.parse(a.date.slice(0, 10))) / 864e5);
        return dist / days > JUMP_KM_PER_DAY;
    }

    // Draws one route into `layer`, split at the antimeridian. Returns how many
    // jumps it drew dashed.
    function draw(layer, entries, { color, weight = 1.5, opacity = 0.5 }) {
        const v = vertices(entries);
        let run = [], jumps = 0;
        const flush = () => {
            if (run.length > 1) L.polyline(run, { color, weight, opacity, interactive: false }).addTo(layer);
            run = [];
        };
        v.forEach((p, i) => {
            const prev = v[i - 1];
            if (prev) {
                if (Math.abs(p.lon - prev.lon) > 180) flush();
                else if (isJump(prev, p)) {
                    flush();
                    L.polyline([[prev.lat, prev.lon], [p.lat, p.lon]], { color, weight: 1.6, opacity: opacity * 0.7, dashArray: '3 8', interactive: false }).addTo(layer);
                    jumps++;
                }
            }
            run.push([p.lat, p.lon]);
        });
        flush();
        return jumps;
    }

    const usable = item => item.type === 'point' ? !!item.date_label : fullDay(item.date_label);
    const entry  = item => ({ lat: item.lat, lon: item.lon, date: item.date_label, type: item.type });

    return { fullDay, usable, entry, vertices, isJump, draw };
})();

// ── Routes of the expedition page ───────────────────────────────────────────
// One chronological route through the itinerary and the specimens. When two or
// more participants can be told apart, each gets their own, and what cannot be
// attributed stays with the itinerary. A legend switches them on and off.
const ExpeditionRoutes = (() => {
    // Blue is the itinerary and green the specimen pins: keep clear of both
    const COLORS = ['#d9480f', '#7048e8', '#c2255c', '#0b7285', '#862e9c', '#e67700', '#495057', '#5f3dc4', '#a61e4d', '#087f5b'];
    const plain = s => String(s ?? '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();

    // Whose specimen: the participant it is linked to; failing that, the one whose
    // surname (and nobody else's) appears in "recorded by".
    function participantOf(item, participants) {
        const linked = participants.find(p => p.id === item.person_id);
        if (linked) return linked;
        const words = plain(item.recorded_by).split(/[^a-z]+/);
        const found = participants.filter(p => {
            const surname = plain(p.name).split(/[^a-z]+/).filter(Boolean).pop();
            return surname && surname.length > 2 && words.includes(surname);
        });
        return found.length === 1 ? found[0] : null;
    }

    function tracks(items, participants) {
        const rows = [];
        let undated = 0;

        items.forEach(item => {
            if (!item.lat || !item.lon) return;
            if (!RouteLine.usable(item)) { if (item.type !== 'point') undated++; return; }
            rows.push({ item, owner: item.type === 'point' ? null : participantOf(item, participants) });
        });

        // Splitting is only worth it when there are two or more to tell apart
        const split = new Set(rows.filter(r => r.owner).map(r => r.owner.id)).size > 1;

        const byKey = new Map();
        rows.forEach(({ item, owner }) => {
            const p = split ? owner : null;
            const key = p ? 'p' + p.id : 'expedition';
            if (!byKey.has(key)) byKey.set(key, { key, label: p?.name, entries: [] });
            byKey.get(key).entries.push(RouteLine.entry(item));
        });

        let next = 0;
        const list = [...byKey.values()].sort((a, b) => (b.key === 'expedition') - (a.key === 'expedition'));
        list.forEach(t => {
            if (t.key !== 'expedition') { t.color = COLORS[next++ % COLORS.length]; return; }
            const points    = t.entries.some(e => e.type === 'point');
            const specimens = t.entries.some(e => e.type !== 'point');
            t.color = '#0d6efd';
            t.label = !specimens ? 'Itinerary'
                : !split ? 'Expedition route'
                : points ? 'Itinerary and unattributed specimens' : 'Unattributed specimens';
        });

        return { list, undated };
    }

    function legend(map, list, undated, jumps) {
        const esc = s => String(s ?? '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
        const note = text => `<div style="color:#6c757d;font-size:11px;margin-top:3px;max-width:220px;">${text}</div>`;
        const ctl = L.control({ position: 'bottomleft' });
        ctl.onAdd = () => {
            const div = L.DomUtil.create('div', 'leaflet-bar');
            div.style.cssText = 'background:#fff;padding:4px 8px;font-size:12px;line-height:1.5;';
            div.innerHTML = `<details${map.getSize().x > 600 ? ' open' : ''}><summary style="cursor:pointer;font-weight:600;">Routes</summary>`
                + '<div style="max-height:150px;overflow-y:auto;">'
                + list.map((t, i) => `<label style="display:flex;align-items:center;gap:5px;margin:0;cursor:pointer;white-space:nowrap;">`
                    + `<input type="checkbox" checked data-i="${i}"><span style="width:14px;height:3px;background:${t.color};display:inline-block;"></span>${esc(t.label)}</label>`).join('')
                + '</div>'
                + (jumps ? note('Dashed: over 150 km a day — a long journey, or a wrong place or date.') : '')
                + (undated ? note(`${undated} specimen(s) without a full date are not joined.`) : '')
                + '</details>';
            L.DomEvent.disableClickPropagation(div);
            L.DomEvent.disableScrollPropagation(div);
            div.querySelectorAll('input').forEach(box => box.addEventListener('change', () => {
                const layer = list[Number(box.dataset.i)].layer;
                if (box.checked) layer.addTo(map); else layer.remove();
            }));
            return div;
        };
        ctl.addTo(map);
    }

    function draw(map, items, participants) {
        const { list, undated } = tracks(items, participants);
        let jumps = 0;
        list.forEach(t => {
            t.layer = L.layerGroup().addTo(map);
            jumps += RouteLine.draw(t.layer, t.entries, { color: t.color, weight: 2.2, opacity: 0.8 });
        });
        // a track with a single place has no line to switch off
        const drawn = list.filter(t => t.layer.getLayers().length);
        if (drawn.length) legend(map, drawn, undated, jumps);
    }

    return { tracks, participantOf, draw };
})();
</script>
