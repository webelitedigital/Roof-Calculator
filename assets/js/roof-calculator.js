/**
 * Roofing Calculator front-end widget.
 *
 * Free provider (default): Photon/Nominatim (OpenStreetMap) address search, OpenFreeMap building
 * outlines, Leaflet satellite map with roof tracing. No API keys.
 * Automatic provider: free address search and map; roof area + pitch measured on the server by the
 * Google Solar API, so the homeowner is never asked how steep the roof is.
 * Google provider (optional): Places autocomplete + Solar API measurement on the server.
 *
 * Steps: 1 Address → 2 Roof → 3 Contact details (lead) → 4 Estimate.
 */
(() => {
	'use strict';

	const cfg = window.RoofCalcConfig;
	if (!cfg) return;

	const STEPS = ['Address', 'Your Roof', 'Your Details', 'Estimate'];
	const COUNTRIES = (cfg.countries || []).map((c) => String(c).toLowerCase());
	const SQFT_PER_M2 = 10.7639;

	/* ------------------------------------------------------------------ */
	/* Helpers                                                             */
	/* ------------------------------------------------------------------ */

	/** Tiny DOM builder. Text is always set via textContent; `html` is only used for static icons. */
	function h(tag, attrs, ...kids) {
		const el = document.createElement(tag);
		if (attrs) {
			for (const [k, v] of Object.entries(attrs)) {
				if (v === null || v === undefined || v === false) continue;
				if (k === 'class') el.className = v;
				else if (k === 'text') el.textContent = v;
				else if (k === 'html') el.innerHTML = v;
				else if (k.startsWith('on')) el.addEventListener(k.slice(2), v);
				else el.setAttribute(k, v === true ? '' : v);
			}
		}
		for (const kid of kids.flat(Infinity)) {
			if (kid === null || kid === undefined || kid === false) continue;
			el.append(kid instanceof Node ? kid : document.createTextNode(String(kid)));
		}
		return el;
	}

	const money = (n) => (cfg.currency || '$') + Math.round(n).toLocaleString('en-US');
	const num = (n) => Math.round(n).toLocaleString('en-US');
	const debounce = (fn, ms) => {
		let t;
		return (...a) => {
			clearTimeout(t);
			t = setTimeout(() => fn(...a), ms);
		};
	};

	/** An error whose message is safe and useful to show the visitor. */
	class UserError extends Error {}

	async function api(path, body) {
		let res;
		try {
			res = await fetch(cfg.restUrl + path, {
				method: 'POST',
				headers: { 'Content-Type': 'application/json' },
				body: JSON.stringify(body),
			});
		} catch (e) {
			throw new UserError('Connection problem. Please check your internet and try again.');
		}
		let data = {};
		try {
			data = await res.json();
		} catch (e) {
			/* non-JSON error page */
		}
		if (!res.ok) throw new UserError(data.message || 'Something went wrong. Please try again.');
		return data;
	}

	async function fetchJSON(url, opts = {}, timeoutMs = 12000) {
		const ctrl = new AbortController();
		const timer = setTimeout(() => ctrl.abort(), timeoutMs);
		try {
			const res = await fetch(url, { ...opts, signal: ctrl.signal });
			if (!res.ok) throw new Error('HTTP ' + res.status);
			return await res.json();
		} finally {
			clearTimeout(timer);
		}
	}

	/* ------------------------------------------------------------------ */
	/* Geometry                                                            */
	/* ------------------------------------------------------------------ */

	const Geo = {
		/** Polygon area in sq ft ([[lat,lng],...]); same formula as the server. */
		areaSqft(pts) {
			const n = pts.length;
			if (n < 3) return 0;
			const lat0 = pts.reduce((s, p) => s + p[0], 0) / n;
			const lng0 = pts.reduce((s, p) => s + p[1], 0) / n;
			const kx = 111320 * Math.cos((lat0 * Math.PI) / 180);
			const ky = 110540;
			const xy = pts.map((p) => [(p[1] - lng0) * kx, (p[0] - lat0) * ky]);
			let sum = 0;
			for (let i = 0; i < n; i++) {
				const j = (i + 1) % n;
				sum += xy[i][0] * xy[j][1] - xy[j][0] * xy[i][1];
			}
			return (Math.abs(sum) / 2) * SQFT_PER_M2;
		},
		contains(pts, lat, lng) {
			let inside = false;
			for (let i = 0, j = pts.length - 1; i < pts.length; j = i++) {
				const [yi, xi] = pts[i];
				const [yj, xj] = pts[j];
				if (yi > lat !== yj > lat && lng < ((xj - xi) * (lat - yi)) / (yj - yi) + xi) inside = !inside;
			}
			return inside;
		},
		centroid(pts) {
			return [pts.reduce((s, p) => s + p[0], 0) / pts.length, pts.reduce((s, p) => s + p[1], 0) / pts.length];
		},
		distM(a, b) {
			const R = 6371000;
			const toRad = (d) => (d * Math.PI) / 180;
			const dLat = toRad(b[0] - a[0]);
			const dLng = toRad(b[1] - a[1]);
			const x = Math.sin(dLat / 2) ** 2 + Math.cos(toRad(a[0])) * Math.cos(toRad(b[0])) * Math.sin(dLng / 2) ** 2;
			return 2 * R * Math.asin(Math.min(1, Math.sqrt(x)));
		},
	};

	/* ------------------------------------------------------------------ */
	/* Free services (OpenStreetMap)                                       */
	/* ------------------------------------------------------------------ */

	const FreeGeocoder = {
		/** Type-ahead suggestions (Photon by Komoot, built on OpenStreetMap). */
		async suggest(q) {
			const params = new URLSearchParams({ q, limit: '10', lang: 'en' });
			// Prefer results near the service area (a preference, not a filter).
			const near = String(cfg.searchNear || '').split(',').map(Number);
			if (near.length === 2 && near.every(Number.isFinite)) {
				params.set('lat', String(near[0]));
				params.set('lon', String(near[1]));
				params.set('zoom', '9');
				params.set('location_bias_scale', '0.3');
			}
			const j = await fetchJSON('https://photon.komoot.io/api/?' + params, {}, 8000);
			// House number the visitor typed, e.g. "821" in "821 Clyde Ave".
			const typed = (q.match(/^\s*(\d+[a-z]?)\b/i) || [])[1] || '';
			const list = (j.features || [])
				.filter((f) => !COUNTRIES.length || COUNTRIES.includes(String(f.properties.countrycode || '').toLowerCase()))
				.map((f) => {
					const p = f.properties;
					const [lng, lat] = f.geometry.coordinates;
					const line2 = [p.city || p.district || p.county, [p.state, p.postcode].filter(Boolean).join(' ')].filter(Boolean).join(', ');
					if (!p.housenumber && typed && f.properties.osm_key === 'highway') {
						// The suggestion service often knows the street but not this house number. Keep the
						// number the visitor typed; the exact house is looked up when they pick it.
						const line1 = `${typed} ${p.name || p.street || ''}`.trim();
						return { line1, line2, label: [line1, line2].filter(Boolean).join(', '), lat, lng, zip: p.postcode || '', exact: false, number: typed, lookup: true };
					}
					const line1 = p.housenumber ? `${p.housenumber} ${p.street || p.name || ''}`.trim() : p.name || p.street || '';
					return { line1, line2, label: [line1, line2].filter(Boolean).join(', '), lat, lng, zip: p.postcode || '', exact: !!p.housenumber, number: p.housenumber || '' };
				})
				.filter((s) => s.line1);
			// Keep the search service's relevance order (it ranks the right street and town first), but move
			// results with a different house number, or no street at all, to the end.
			const wrong = (s) => (typed && s.exact ? normNumber(s.number) !== normNumber(typed) : !s.exact && !s.lookup) ? 1 : 0;
			const seen = new Set();
			return list
				.map((s, i) => ({ s, i }))
				.sort((a, b) => wrong(a.s) - wrong(b.s) || a.i - b.i)
				.map((x) => x.s)
				.filter((s) => (seen.has(s.label) ? false : seen.add(s.label)))
				.slice(0, 5);
		},

		/** Single lookup when the visitor presses the button without picking a suggestion (Nominatim). */
		async search(q) {
			const params = new URLSearchParams({ q, format: 'jsonv2', addressdetails: '1', limit: '1' });
			if (COUNTRIES.length) params.set('countrycodes', COUNTRIES.join(','));
			const j = await fetchJSON('https://nominatim.openstreetmap.org/search?' + params, {}, 10000);
			if (!j.length) return null;
			const r = j[0];
			const a = r.address || {};
			const line1 = [a.house_number, a.road].filter(Boolean).join(' ');
			const line2 = [a.city || a.town || a.village || a.suburb || a.county, [a.state, a.postcode].filter(Boolean).join(' ')].filter(Boolean).join(', ');
			const label = [line1, line2].filter(Boolean).join(', ') || r.display_name;
			return { label, lat: +r.lat, lng: +r.lon, zip: a.postcode || '', exact: !!a.house_number, number: a.house_number || '' };
		},
	};

	/* ---------- Building outlines from vector map tiles ---------- */
	// OpenFreeMap serves OpenStreetMap data as cached vector tiles: free, no key, commercial use allowed.
	// One small tile (~0.1 s) contains every building outline around the address.

	const TILE_Z = 14;
	const TALL_BUILDING_M = 12; // Buildings this tall (about 4 floors) visibly lean in satellite photos.
	let tileTemplatePromise = null;

	function tileTemplate() {
		if (!tileTemplatePromise) {
			tileTemplatePromise = fetchJSON(cfg.buildingTiles || 'https://tiles.openfreemap.org/planet', {}, 10000)
				.then((tj) => tj.tiles[0])
				.catch((e) => {
					tileTemplatePromise = null; // Retry next time.
					throw e;
				});
		}
		return tileTemplatePromise;
	}

	/**
	 * Minimal Mapbox Vector Tile decoder.
	 * Returns { layerName: { extent, features: [{ type, geom, props }] } } for the requested layers.
	 * type: 1 point, 2 line, 3 polygon. geom: arrays of [x,y] tile pixels (points: one array; polygons: rings).
	 */
	function decodeTile(buf, wanted) {
		let pos = 0;
		const varint = () => {
			let res = 0;
			let shift = 0;
			let b;
			do {
				b = buf[pos++];
				res += (b & 0x7f) * 2 ** shift;
				shift += 7;
			} while (b & 0x80);
			return res;
		};
		const skip = (wire) => {
			if (wire === 0) varint();
			else if (wire === 1) pos += 8;
			else if (wire === 2) {
				const len = varint(); // Read the length first: `pos += varint()` would use the old pos.
				pos += len;
			} else if (wire === 5) pos += 4;
			else throw new Error('Unsupported wire type ' + wire);
		};
		const ascii = (start, end) => {
			let s = '';
			for (let i = start; i < end; i++) s += String.fromCharCode(buf[i]);
			return s;
		};
		const zigzag = (n) => (n >>> 1) ^ -(n & 1);
		const out = {};

		while (pos < buf.length) {
			const tag = varint();
			if (tag >> 3 !== 3 || (tag & 7) !== 2) {
				skip(tag & 7);
				continue;
			}
			const layerEnd = varint() + pos;
			let name = '';
			let extent = 4096;
			const keys = [];
			const values = [];
			const raw = [];
			while (pos < layerEnd) {
				const t = varint();
				const field = t >> 3;
				const wire = t & 7;
				if (field === 1 && wire === 2) {
					const len = varint();
					name = ascii(pos, pos + len); // Layer names are ASCII.
					pos += len;
				} else if (field === 5 && wire === 0) {
					extent = varint();
				} else if (!wanted.includes(name) && name !== '') {
					skip(wire); // Not a layer we need: skip features, keys and values cheaply.
				} else if (field === 3 && wire === 2) {
					const len = varint();
					keys.push(ascii(pos, pos + len));
					pos += len;
				} else if (field === 4 && wire === 2) {
					const end = varint() + pos;
					let v = null;
					while (pos < end) {
						const vt = varint();
						if (vt >> 3 === 1 && (vt & 7) === 2) {
							const len = varint();
							v = new TextDecoderLite(buf, pos, pos + len).toString();
							pos += len;
						} else if ((vt & 7) === 0) v = varint();
						else skip(vt & 7);
					}
					values.push(v);
				} else if (field === 2 && wire === 2) {
					const end = varint() + pos;
					const f = { type: 0, geom: null, tags: [] };
					while (pos < end) {
						const ft = varint();
						const ff = ft >> 3;
						if (ff === 2 && (ft & 7) === 2) {
							const tend = varint() + pos;
							while (pos < tend) f.tags.push(varint());
						} else if (ff === 3 && (ft & 7) === 0) f.type = varint();
						else if (ff === 4 && (ft & 7) === 2) {
							const gend = varint() + pos;
							f.geom = [];
							while (pos < gend) f.geom.push(varint());
						} else skip(ft & 7);
					}
					raw.push(f);
				} else {
					skip(wire);
				}
			}
			if (!wanted.includes(name)) continue;

			const features = [];
			for (const f of raw) {
				if (!f.geom) continue;
				const props = {};
				for (let i = 0; i + 1 < f.tags.length; i += 2) props[keys[f.tags[i]]] = values[f.tags[i + 1]];
				const parts = [];
				let x = 0;
				let y = 0;
				let part = null;
				let i = 0;
				while (i < f.geom.length) {
					const cmd = f.geom[i] & 7;
					const count = f.geom[i] >> 3;
					i++;
					if (cmd === 7) {
						if (part) parts.push(part);
						part = null;
						continue;
					}
					for (let k = 0; k < count; k++) {
						x += zigzag(f.geom[i++]);
						y += zigzag(f.geom[i++]);
						if (cmd === 1 && f.type !== 1) {
							if (part) parts.push(part);
							part = [[x, y]];
						} else if (part) part.push([x, y]);
						else part = [[x, y]];
					}
				}
				if (part) parts.push(part);
				features.push({ type: f.type, geom: parts, props });
			}
			out[name] = { extent, features };
		}
		return out;
	}

	/** UTF-8 decoding without TextDecoder (house numbers can contain non-ASCII, e.g. "½"). */
	function TextDecoderLite(buf, start, end) {
		this.toString = () => {
			try {
				return decodeURIComponent(Array.from(buf.subarray(start, end), (b) => '%' + b.toString(16).padStart(2, '0')).join(''));
			} catch (e) {
				return '';
			}
		};
	}

	/** Distance in metres from a point to the nearest edge of a polygon. */
	function distToPolygonM(pts, lat, lng) {
		const kx = 111320 * Math.cos((lat * Math.PI) / 180);
		const ky = 110540;
		const xy = pts.map((p) => [(p[1] - lng) * kx, (p[0] - lat) * ky]); // Point is the origin.
		let best = Infinity;
		for (let i = 0; i < xy.length; i++) {
			const [ax, ay] = xy[i];
			const [bx, by] = xy[(i + 1) % xy.length];
			const dx = bx - ax;
			const dy = by - ay;
			const len2 = dx * dx + dy * dy;
			const t = len2 ? Math.max(0, Math.min(1, -(ax * dx + ay * dy) / len2)) : 0;
			best = Math.min(best, Math.hypot(ax + t * dx, ay + t * dy));
		}
		return best;
	}

	const normNumber = (s) => String(s || '').trim().toLowerCase().replace(/\s+/g, '');

	/**
	 * Find the home's building outline as [[lat,lng],...], or null.
	 * 1. If the address has a house number, use the matching house-number point from the map data
	 *    (geocoders often place the pin on the street, not on the house).
	 * 2. Otherwise use the building under the pin, or the nearest building edge within 35 m.
	 */
	async function findBuilding(lat, lng, houseNumber) {
		const n = 2 ** TILE_Z;
		const rad = (lat * Math.PI) / 180;
		const tx = Math.floor(((lng + 180) / 360) * n);
		const ty = Math.floor(((1 - Math.log(Math.tan(rad) + 1 / Math.cos(rad)) / Math.PI) / 2) * n);
		const url = (await tileTemplate()).replace('{z}', TILE_Z).replace('{x}', tx).replace('{y}', ty);

		const ctrl = new AbortController();
		const timer = setTimeout(() => ctrl.abort(), 12000);
		let buf;
		try {
			const res = await fetch(url, { signal: ctrl.signal });
			if (!res.ok) throw new Error('HTTP ' + res.status);
			buf = new Uint8Array(await res.arrayBuffer());
		} finally {
			clearTimeout(timer);
		}

		const tile = decodeTile(buf, ['building', 'housenumber']);
		const toLatLng = (extent) => ([px, py]) => {
			const x = (tx + px / extent) / n;
			const y = (ty + py / extent) / n;
			return [(Math.atan(Math.sinh(Math.PI * (1 - 2 * y))) * 180) / Math.PI, x * 360 - 180];
		};

		// 1. Snap the target point to the matching house number, if any.
		let target = [lat, lng];
		const want = normNumber(houseNumber);
		if (want && tile.housenumber) {
			const conv = toLatLng(tile.housenumber.extent);
			let bestD = 120; // Metres: only accept matches on the same block.
			for (const f of tile.housenumber.features) {
				const nums = normNumber(f.props.housenumber).split(/[;,-]/);
				if (!nums.includes(want)) continue;
				for (const part of f.geom) {
					for (const p of part) {
						const ll = conv(p);
						const d = Geo.distM([lat, lng], ll);
						if (d < bestD) {
							bestD = d;
							target = ll;
						}
					}
				}
			}
		}

		// 2. Group rings into buildings. Per the vector tile spec an outer ring winds clockwise (positive
		//    signed area in tile pixels) and the holes that follow it (light wells, courtyards) wind the other
		//    way. Holes are open to the sky, so they are cut out of the roof area.
		if (!tile.building) return null;
		const conv = toLatLng(tile.building.extent);
		const signed = (ring) => {
			let s = 0;
			for (let i = 0; i < ring.length; i++) {
				const [x1, y1] = ring[i];
				const [x2, y2] = ring[(i + 1) % ring.length];
				s += x1 * y2 - x2 * y1;
			}
			return s;
		};
		const toPts = (ring) => {
			const pts = ring.map(conv);
			const a = pts[0];
			const b = pts[pts.length - 1];
			if (pts.length > 1 && a[0] === b[0] && a[1] === b[1]) pts.pop();
			return pts;
		};
		const buildings = [];
		for (const f of tile.building.features) {
			if (f.type !== 3) continue;
			let current = null;
			for (const ring of f.geom) {
				const s = signed(ring);
				if (s === 0) continue;
				const pts = toPts(ring);
				if (pts.length < 3) continue;
				if (s > 0) {
					current = { outer: pts, holes: [], height: Number(f.props && f.props.render_height) || 0 };
					buildings.push(current);
				} else if (current) {
					current.holes.push(pts);
				}
			}
		}

		// 3. Building containing the target (a point inside a light well still counts), else the nearest
		//    building edge within 35 m.
		let hit = null;
		let hitArea = Infinity;
		let near = null;
		let nearDist = 35;
		for (const b of buildings) {
			if (Geo.contains(b.outer, target[0], target[1])) {
				const area = Geo.areaSqft(b.outer); // Smallest containing outline = the building itself.
				if (area < hitArea) {
					hitArea = area;
					hit = b;
				}
			} else {
				const d = distToPolygonM(b.outer, target[0], target[1]);
				if (d < nearDist) {
					nearDist = d;
					near = b;
				}
			}
		}
		return hit || near;
	}

	/** Roof footprint in sq ft: the outline minus any holes (light wells, courtyards). */
	function footprintSqft(outer, holes) {
		const full = Geo.areaSqft(outer);
		const cut = (holes || []).reduce((s, h) => s + Geo.areaSqft(h), 0);
		// Same sanity cap as the server: holes never remove more than 60% of a building.
		return cut > 0 && cut <= 0.6 * full ? full - cut : full;
	}

	/* ------------------------------------------------------------------ */
	/* Google (optional provider)                                          */
	/* ------------------------------------------------------------------ */

	let googlePromise = null;
	function loadGoogle() {
		if (googlePromise) return googlePromise;
		googlePromise = new Promise((resolve, reject) => {
			if (window.google && google.maps && google.maps.importLibrary) return resolve();
			window.__roofcalcGoogleReady = () => resolve();
			const s = document.createElement('script');
			s.src =
				'https://maps.googleapis.com/maps/api/js?' +
				new URLSearchParams({ key: cfg.mapsKey, v: 'weekly', loading: 'async', callback: '__roofcalcGoogleReady' });
			s.async = true;
			s.onerror = () => reject(new Error('Google Maps failed to load'));
			document.head.append(s);
		});
		return googlePromise;
	}

	/**
	 * Roof area from a footprint, exactly as the server calculates it, so the map, the contact step
	 * and the final estimate all show the same number: footprint × (1 + overhang %) ÷ cos(pitch).
	 * Flat roofs (parapets, no eaves) get no overhang allowance.
	 * Rounded the same way as the server response (to the nearest 10 sq ft).
	 */
	function roofAreaSqft(footprintSqft, rise) {
		const flat = (Number(rise) || 0) <= (Number(cfg.flatMaxRise) || 2);
		const overhang = flat ? 1 : 1 + (Number(cfg.overhang) || 0) / 100;
		const slope = 1 / Math.cos(Math.atan((Number(rise) || 0) / 12));
		return Math.round(Math.round(footprintSqft * overhang * slope) / 10) * 10;
	}

	/** Roof types suited to a rise per 12". All types are always offered; this only picks a sensible default. */
	function suitedFor(rise) {
		const all = cfg.materials || [];
		if (rise === null || rise === undefined || Number.isNaN(rise)) return all;
		const want = rise <= (cfg.flatMaxRise ?? 2) ? 'flat' : 'pitched';
		return all.filter((m) => !m.roof || m.roof === 'any' || m.roof === want);
	}

	/* ------------------------------------------------------------------ */
	/* Icons                                                               */
	/* ------------------------------------------------------------------ */

	function pitchIcon(rise) {
		const hgt = Math.min(30, 3 + rise * 2.1);
		return `<svg viewBox="0 0 64 40" aria-hidden="true" focusable="false"><path d="M4 36 L32 ${36 - hgt} L60 36 Z"/><rect x="12" y="36" width="40" height="3"/></svg>`;
	}

	/* ------------------------------------------------------------------ */
	/* Widget                                                              */
	/* ------------------------------------------------------------------ */

	let uidCounter = 0;

	class RoofCalc {
		constructor(root) {
			this.root = root;
			root.__roofcalc = this; // Debug handle.
			this.uid = ++uidCounter;
			this.s = {
				address: null,
				material: (cfg.materials[0] || {}).id || '',
				pitch: '', // Visitor must choose: guessing a slope skews the area (a flat roof priced as 6/12 is +12%).
				outline: null,
				holes: [],
				source: null,
				token: null,
				measured: false,
				roof: null,
				name: '',
			};

			this.progress = h(
				'ol',
				{ class: 'rc-progress' },
				STEPS.map((label, i) => h('li', null, h('span', { class: 'rc-dot', text: String(i + 1) }), h('span', { class: 'rc-step-label', text: label })))
			);
			this.body = h('div', { class: 'rc-body', 'aria-live': 'polite' });

			root.textContent = '';
			root.append(
				h(
					'div',
					{ class: 'rc-card' },
					h(
						'div',
						{ class: 'rc-head' },
						h('div', { class: 'rc-eyebrow', text: 'Instant Roof Estimate' }),
						h('div', { class: 'rc-title', text: 'What Will My New Roof Cost?' })
					),
					this.progress,
					this.body
				)
			);
			this.stepAddress();
		}

		colors() {
			const cs = getComputedStyle(this.root);
			return {
				accent: cs.getPropertyValue('--rc-accent').trim() || '#c39c57',
				dark: cs.getPropertyValue('--rc-dark').trim() || '#17224d',
			};
		}

		setStep(i) {
			[...this.progress.children].forEach((li, j) => {
				li.classList.toggle('is-active', j === i);
				li.classList.toggle('is-done', j < i);
			});
			if (this.map && this.map.remove) {
				this.map.remove();
			}
			this.map = null;
			this.body.textContent = '';
			if (i > 0 && this.root.getBoundingClientRect().top < 0) {
				this.root.scrollIntoView({ behavior: 'smooth', block: 'start' });
			}
		}

		alert(msg, type = 'error') {
			return h('div', { class: `rc-alert rc-alert--${type}`, role: type === 'error' ? 'alert' : null, text: msg });
		}

		spinner(msg) {
			return h('div', { class: 'rc-loading' }, h('span', { class: 'rc-spinner' }), h('span', { text: msg }));
		}

		/** '← Back' link shown at the top of steps 2 and 3. */
		backButton(onClick, label = 'Back') {
			return h('button', { type: 'button', class: 'rc-back', onclick: onClick }, h('span', { 'aria-hidden': 'true', text: '← ' }), label);
		}

		restart() {
			Object.assign(this.s, { address: null, outline: null, holes: [], height: 0, source: null, token: null, measured: false, roof: null, name: '', homeSqft: 0, measureMode: 'map', pin: null, solarMissed: false });
			this.materialPicked = false;
			this.stepAddress();
		}

		addressLine() {
			return h(
				'p',
				{ class: 'rc-addr' },
				h('span', { class: 'rc-addr-text', text: this.s.address.label }),
				h('button', { type: 'button', class: 'rc-link', text: 'Change', onclick: () => this.stepAddress(this.s.address.label) })
			);
		}

		/* ---------------- Step 1: address ---------------- */

		stepAddress(prefill = '') {
			this.setStep(0);
			const errBox = h('div');
			this.body.append(
				h('h3', { class: 'rc-h', text: 'Enter Your Address' }),
				h('p', { class: 'rc-sub', text: 'We’ll find your roof on satellite imagery and show you a price range in about 2 minutes. Free, with no obligation.' })
			);

			if (cfg.provider === 'google') {
				this.addressGoogle(errBox);
				return;
			}

			const input = h('input', {
				type: 'text',
				class: 'rc-input',
				placeholder: 'Start typing your street address…',
				autocomplete: 'street-address',
				'aria-label': 'Home address',
				'aria-autocomplete': 'list',
				value: prefill,
			});
			const list = h('ul', { class: 'rc-suggest', role: 'listbox', hidden: true });
			const btn = h('button', { type: 'submit', class: 'rc-btn', text: 'Find My Roof' });

			let items = [];
			let active = -1;
			let chosen = null;
			let seq = 0;

			const close = () => {
				list.hidden = true;
				active = -1;
			};
			const renderList = () => {
				list.textContent = '';
				items.forEach((it, i) =>
					list.append(
						h(
							'li',
							{
								role: 'option',
								class: i === active ? 'is-active' : null,
								'aria-selected': i === active ? 'true' : 'false',
								onmousedown: (e) => {
									e.preventDefault();
									pick(it);
								},
							},
							h('strong', { text: it.line1 }),
							it.line2 ? h('span', { text: it.line2 }) : null
						)
					)
				);
				list.hidden = !items.length;
			};
			const go = async (place) => {
				errBox.textContent = '';
				btn.disabled = true;
				btn.textContent = 'Searching…';
				let found = place;
				try {
					if (!found) found = await FreeGeocoder.search(input.value.trim());
					else if (found.lookup) {
						// A street suggestion carrying the typed house number: find that exact house (Nominatim).
						// If it isn't found, keep the street point; the map lookup still snaps to the house number.
						const exact = await FreeGeocoder.search(found.label).catch(() => null);
						if (exact && exact.exact && normNumber(exact.number) === normNumber(found.number)) found = exact;
					}
					if (!found) throw new UserError('We couldn’t find that address. Please check it, and include your city and ZIP code.');
				} catch (e) {
					errBox.append(this.alert(e instanceof UserError ? e.message : 'Address search is busy right now. Please try again in a moment.'));
					btn.disabled = false;
					btn.textContent = 'Find My Roof';
					return;
				}
				this.s.address = found;
				if (cfg.provider === 'auto') this.measureAuto();
				else this.stepRoofFree();
			};
			const pick = (it) => {
				chosen = it;
				input.value = it.label;
				close();
				go(it);
			};

			input.addEventListener(
				'input',
				debounce(async () => {
					chosen = null;
					const q = input.value.trim();
					const mySeq = ++seq;
					if (q.length < 4) {
						items = [];
						renderList();
						return;
					}
					try {
						const res = await FreeGeocoder.suggest(q);
						if (mySeq !== seq) return;
						items = res;
						active = -1;
						renderList();
					} catch (e) {
						/* Suggestions are a convenience; the button still works. */
					}
				}, 350)
			);
			input.addEventListener('keydown', (e) => {
				if (list.hidden) return;
				if (e.key === 'ArrowDown') {
					active = Math.min(items.length - 1, active + 1);
					renderList();
					e.preventDefault();
				} else if (e.key === 'ArrowUp') {
					active = Math.max(0, active - 1);
					renderList();
					e.preventDefault();
				} else if (e.key === 'Enter' && active >= 0) {
					e.preventDefault();
					pick(items[active]);
				} else if (e.key === 'Escape') {
					close();
				}
			});
			input.addEventListener('blur', () => setTimeout(close, 150));

			const form = h(
				'form',
				{
					class: 'rc-address',
					onsubmit: (e) => {
						e.preventDefault();
						if (input.value.trim().length < 5) {
							errBox.textContent = '';
							errBox.append(this.alert('Please enter your full street address.'));
							return;
						}
						go(chosen);
					},
				},
				h('div', { class: 'rc-ac' }, input, list),
				btn
			);

			this.body.append(form, errBox, h('p', { class: 'rc-fine', text: 'Your information is never sold or shared.' }));
			if (!prefill) setTimeout(() => input.focus({ preventScroll: true }), 0);
		}

		async addressGoogle(errBox) {
			const wrap = h('div', { class: 'rc-ac rc-ac--google' });
			this.body.append(wrap, errBox, h('p', { class: 'rc-fine', text: 'Your information is never sold or shared.' }));
			try {
				await loadGoogle();
				const { PlaceAutocompleteElement } = await google.maps.importLibrary('places');
				const ac = new PlaceAutocompleteElement(COUNTRIES.length ? { includedRegionCodes: COUNTRIES } : {});
				wrap.append(ac);
				const handle = async (place) => {
					try {
						await place.fetchFields({ fields: ['formattedAddress', 'location', 'addressComponents'] });
						const zip = (place.addressComponents || []).find((c) => (c.types || []).includes('postal_code'));
						this.s.address = {
							label: place.formattedAddress,
							lat: place.location.lat(),
							lng: place.location.lng(),
							zip: zip ? zip.longText : '',
						};
						this.measureGoogle();
					} catch (e) {
						errBox.textContent = '';
						errBox.append(this.alert('We couldn’t load that address. Please try again.'));
					}
				};
				ac.addEventListener('gmp-select', (e) => handle(e.placePrediction.toPlace()));
				ac.addEventListener('gmp-placeselect', (e) => handle(e.place)); // Older API versions.
			} catch (e) {
				errBox.append(this.alert('The map service failed to load. Please refresh the page, or call us.'));
			}
		}

		/* ---------------- Step 2 (automatic): measured from the address ---------------- */

		/**
		 * Automatic mode: the server measures area and pitch with the Google Solar API, so the homeowner
		 * is never asked how steep the roof is. The free map data first finds the house, so Google
		 * measures that building rather than whatever is nearest the street pin.
		 * @param {?number} lat  Pin moved by the visitor ("Re-measure at Pin").
		 */
		async measureAuto(lat = null, lng = null) {
			const a = this.s.address;
			this.setStep(1);
			this.body.append(this.spinner('Measuring your roof from satellite imagery…'));
			let pin = lat !== null ? [lat, lng] : [a.lat, a.lng];
			if (lat === null) {
				try {
					const b = await findBuilding(a.lat, a.lng, a.number);
					if (b) {
						const c = Geo.centroid(b.outer);
						// Use the outline's centre when it lies on the roof (L-shaped homes may not), else the address point.
						pin = Geo.contains(b.outer, c[0], c[1]) ? c : Geo.contains(b.outer, a.lat, a.lng) ? [a.lat, a.lng] : c;
					}
				} catch (e) {
					/* Map data is only a helper here; Google can still measure at the address point. */
				}
			}
			try {
				const r = await api('measure', { lat: pin[0], lng: pin[1], address: a.label, zip: a.zip });
				if (!r.measured) {
					// No satellite roof data for this home: fall back to the map outline (pitch is assumed).
					this.s.solarMissed = true;
					this.stepRoofFree();
					return;
				}
				this.s.solarMissed = false;
				this.s.token = r.token;
				this.s.measured = true;
				this.s.roof = r.roof;
				this.stepRoofAuto(pin[0], pin[1]);
			} catch (e) {
				this.body.textContent = '';
				this.body.append(this.alert(e.message), h('button', { type: 'button', class: 'rc-btn', text: 'Try Another Address', onclick: () => this.stepAddress(a.label) }));
			}
		}

		stepRoofAuto(pinLat, pinLng) {
			this.setStep(1);
			this.s.pin = [pinLat, pinLng];
			const r = this.s.roof;
			const c = this.colors();
			const mapEl = h('div', { class: 'rc-map' });
			const choices = h('div', { class: 'rc-choices' });
			const remeasure = h('button', {
				type: 'button',
				class: 'rc-btn rc-btn--small',
				text: 'Re-measure at Pin',
				hidden: true,
				onclick: () => this.measureAuto(this.s.pin[0], this.s.pin[1]),
			});

			this.body.append(
				this.backButton(() => this.stepAddress(this.s.address.label)),
				h('h3', { class: 'rc-h', text: 'We Measured Your Roof' }),
				this.addressLine(),
				h('div', { class: 'rc-map-wrap' }, mapEl),
				this.stats(r),
				r.distance_m > 30 ? this.alert('The highlighted roof may be a nearby building. If so, drag the pin onto your roof and press “Re-measure at Pin”.', 'info') : '',
				h('div', { class: 'rc-tools' }, h('span', { class: 'rc-fine', text: 'Wrong house? Drag the pin onto your roof.' }), remeasure),
				choices,
				h('button', { type: 'button', class: 'rc-btn rc-btn--block', text: 'Continue', onclick: () => this.stepContact() })
			);
			this.renderChoices(choices, false, parseInt(r.pitch, 10));

			if (!window.L) {
				mapEl.replaceWith(this.alert('The map could not be displayed, but you can still continue.', 'info'));
				return;
			}
			try {
				const center = r.center ? [r.center.lat, r.center.lng] : [pinLat, pinLng];
				const map = L.map(mapEl, { scrollWheelZoom: false, zoomSnap: 0.5 }).setView(center, 20);
				L.tileLayer(cfg.tileUrl, { maxZoom: 21, maxNativeZoom: 19, attribution: cfg.tileAttr }).addTo(map);
				if (r.bbox) {
					const bounds = [[r.bbox.south, r.bbox.west], [r.bbox.north, r.bbox.east]];
					L.rectangle(bounds, { color: c.accent, weight: 3, fillColor: c.accent, fillOpacity: 0.15, interactive: false }).addTo(map);
					map.fitBounds(bounds, { maxZoom: 20, padding: [30, 30] });
				}
				const icon = L.divIcon({ className: 'rc-pin', html: '<span aria-hidden="true"></span>', iconSize: [26, 26], iconAnchor: [13, 13] });
				const marker = L.marker([pinLat, pinLng], { icon, draggable: true, keyboard: false, autoPan: true, title: 'Drag onto your roof' }).addTo(map);
				marker.on('dragend', () => {
					const p = marker.getLatLng();
					if (Geo.distM([this.s.address.lat, this.s.address.lng], [p.lat, p.lng]) > 350) {
						marker.setLatLng(this.s.pin);
						return;
					}
					this.s.pin = [p.lat, p.lng];
					remeasure.hidden = false;
				});
				this.map = map;
				setTimeout(() => map.invalidateSize(), 60);
			} catch (e) {
				mapEl.replaceWith(this.alert('The map could not be displayed, but you can still continue.', 'info'));
			}
		}

		/* ---------------- Step 2 (free): confirm / trace roof ---------------- */

		stepRoofFree(restore = false) {
			this.setStep(1);
			if (!window.L) {
				this.body.append(this.alert('The map failed to load. Please refresh the page.'));
				return;
			}
			const a = this.s.address;
			const c = this.colors();
			const mapEl = h('div', { class: 'rc-map' });
			this.statusEl = h('div', { class: 'rc-map-status' });
			this.areaEl = h('div', { class: 'rc-area' });
			this.toolsEl = h('div', { class: 'rc-tools' });
			const choices = h('div', { class: 'rc-choices' });
			const errBox = h('div');
			this.contBtn = h('button', {
				type: 'button',
				class: 'rc-btn rc-btn--block',
				text: 'Continue',
				disabled: true,
				onclick: () => this.submitOutline(errBox),
			});

			// Two ways to size the roof: on the map (auto outline / trace) or by entering the home's size.
			this.mapPanel = h('div', { class: 'rc-panel' }, this.statusEl, h('div', { class: 'rc-map-wrap' }, mapEl, this.areaEl), this.toolsEl);
			this.sizePanel = this.sizeForm();
			this.tabs = h(
				'div',
				{ class: 'rc-tabs', role: 'tablist' },
				[
					['map', 'Find on Map'],
					['size', 'Enter Home Size'],
				].map(([mode, label]) =>
					h('button', { type: 'button', role: 'tab', class: 'rc-tab', 'data-mode': mode, text: label, onclick: () => this.setMeasureMode(mode) })
				)
			);

			this.body.append(
				this.backButton(() => this.stepAddress(a.label)),
				h('h3', { class: 'rc-h', text: 'Confirm Your Roof' }),
				this.addressLine(),
				cfg.provider === 'auto' && this.s.solarMissed
					? this.alert('We couldn’t measure this roof automatically from satellite data. Please confirm your roof on the map, and our team will double-check the measurement.', 'info')
					: '',
				this.tabs,
				this.mapPanel,
				this.sizePanel,
				choices,
				errBox,
				this.contBtn,
				h('button', {
					type: 'button',
					class: 'rc-link rc-skip',
					text: 'Can’t find your roof? Skip this step and an expert will measure it for you.',
					onclick: () => this.submitOutline(errBox, true),
				})
			);

			const auto = cfg.provider === 'auto';
			if (auto) {
				// Automatic mode never asks for steepness: without satellite data, a typical pitch is assumed.
				this.s.pitch = cfg.assumedPitch || 'medium';
				const assumed = (cfg.pitches || []).find((x) => x.id === this.s.pitch);
				this.renderChoices(choices, false, assumed ? assumed.rise : null);
			} else {
				this.renderChoices(choices, true);
			}
			this.setMeasureMode(restore && this.s.measureMode === 'size' ? 'size' : 'map');

			let map;
			try {
				map = L.map(mapEl, { scrollWheelZoom: false, zoomSnap: 0.5 }).setView([a.lat, a.lng], 20);
				L.tileLayer(cfg.tileUrl, { maxZoom: 21, maxNativeZoom: 19, attribution: cfg.tileAttr }).addTo(map);
				L.circleMarker([a.lat, a.lng], { radius: 6, color: '#fff', weight: 2, fillColor: c.dark, fillOpacity: 1, interactive: false }).addTo(map);
			} catch (e) {
				this.setStatus('error', 'The map could not be displayed. Please enter your home size instead.');
				this.setMeasureMode('size');
				return;
			}
			this.layers = L.layerGroup().addTo(map);
			this.map = map;
			map.on('click', (e) => this.onMapClick(e));
			setTimeout(() => map.invalidateSize(), 60);

			if (restore && this.s.outline) {
				// Coming back from step 3: keep the roof the visitor already confirmed or traced.
				this.mode = 'select';
				this.setOutline(this.s.outline, this.s.source, this.s.holes);
				this.map.fitBounds(L.polygon(this.s.outline).getBounds(), { maxZoom: 20, padding: [40, 40] });
				this.setStatus('success', 'This is the roof you selected. Tap a different roof to change it.');
				this.setTools(this.outlineTools());
				return;
			}
			this.lookupBuilding(a.lat, a.lng, a.number);
		}

		currentRise() {
			const p = (cfg.pitches || []).find((x) => x.id === this.s.pitch);
			return p ? p.rise : null;
		}

		/** Refresh the roof-area labels (map badge and home-size form) for the current pitch. */
		refreshArea() {
			const rise = this.currentRise();
			const pickSlope = 'Choose your roof’s slope below to see the roof area';
			if (this.areaEl) {
				const tracing = this.mode === 'trace';
				const pts = tracing ? (this.trace && this.trace.length >= 3 ? this.trace : null) : this.s.outline;
				const fp = pts ? footprintSqft(pts, tracing ? [] : this.s.holes) : 0;
				this.areaEl.textContent = !pts ? '' : rise === null ? pickSlope : `Roof area ≈ ${num(roofAreaSqft(fp, rise))} sq ft`;
			}
			if (this.sizeAreaEl) {
				const fp = this.sizeValid() ? this.s.homeSqft / (this.s.stories || 1) + (this.s.garage ? Number(cfg.garageSqft) || 440 : 0) : 0;
				this.sizeAreaEl.textContent = !fp ? '' : rise === null ? pickSlope : `Estimated roof area ≈ ${num(roofAreaSqft(fp, rise))} sq ft`;
			}
		}

		setMeasureMode(mode) {
			this.s.measureMode = mode;
			this.mapPanel.hidden = mode !== 'map';
			this.sizePanel.hidden = mode !== 'size';
			this.tabs.querySelectorAll('.rc-tab').forEach((t) => {
				const on = t.dataset.mode === mode;
				t.classList.toggle('is-active', on);
				t.setAttribute('aria-selected', on ? 'true' : 'false');
			});
			if (mode === 'map' && this.map) setTimeout(() => this.map.invalidateSize(), 30);
			if (mode === 'size') {
				const input = this.sizePanel.querySelector('input[type=number]');
				if (input) setTimeout(() => input.focus({ preventScroll: true }), 0);
			}
			this.updateContinue();
		}

		sizeValid() {
			const v = this.s.homeSqft || 0;
			return v >= 400 && v <= 15000;
		}

		updateContinue() {
			if (!this.contBtn) return;
			const measured = this.s.measureMode === 'size' ? this.sizeValid() : !!this.s.outline;
			this.contBtn.disabled = !measured || !this.s.pitch;
		}

		sizeForm() {
			if (!this.s.stories) this.s.stories = 1;
			const sqft = h('input', {
				type: 'number',
				class: 'rc-input',
				min: '400',
				max: '15000',
				step: '10',
				inputmode: 'numeric',
				placeholder: 'e.g. 1800',
				value: this.s.homeSqft || null,
				'aria-label': 'Home living area in square feet',
			});
			const stories = h(
				'select',
				{ class: 'rc-input', 'aria-label': 'Number of stories' },
				[1, 2, 3].map((n) => h('option', { value: String(n), selected: this.s.stories === n, text: n === 1 ? '1 story' : `${n} stories` }))
			);
			const garage = h('input', { type: 'checkbox', checked: !!this.s.garage });
			sqft.addEventListener('input', () => {
				this.s.homeSqft = parseInt(sqft.value, 10) || 0;
				this.refreshArea();
				this.updateContinue();
			});
			stories.addEventListener('change', () => {
				this.s.stories = parseInt(stories.value, 10) || 1;
				this.refreshArea();
			});
			garage.addEventListener('change', () => {
				this.s.garage = garage.checked;
				this.refreshArea();
			});
			return h(
				'div',
				{ class: 'rc-size', hidden: true },
				h('p', {
					class: 'rc-sub',
					text: 'No map needed. Enter your home’s living area (it’s on your listing, tax bill or appraisal) and we’ll estimate your roof from it.',
				}),
				h(
					'div',
					{ class: 'rc-grid rc-grid--2' },
					h('label', { class: 'rc-field' }, h('span', { text: 'Home size (sq ft)' }), sqft),
					h('label', { class: 'rc-field' }, h('span', { text: 'Stories' }), stories)
				),
				h('label', { class: 'rc-consent rc-check' }, garage, h('span', { text: 'Attached garage under the same roof' })),
				(this.sizeAreaEl = h('div', { class: 'rc-size-area', 'aria-live': 'polite' }))
			);
		}

		setStatus(type, msg) {
			this.statusEl.textContent = '';
			this.statusEl.append(type === 'loading' ? this.spinner(msg) : this.alert(msg, type));
		}

		setTools(tools) {
			this.toolsEl.textContent = '';
			for (const t of tools) {
				this.toolsEl.append(
					h('button', {
						type: 'button',
						class: 'rc-btn rc-btn--small' + (t.primary ? '' : ' rc-btn--ghost'),
						text: t.label,
						'data-tool': t.id || null,
						onclick: t.onClick,
					})
				);
			}
		}

		setOutline(pts, source, holes = []) {
			this.layers.clearLayers();
			this.s.outline = pts;
			this.s.holes = pts && holes ? holes : [];
			this.s.source = source;
			if (pts) {
				const c = this.colors();
				// Holes (light wells, courtyards) draw as cut-outs and are left out of the area.
				this.outlineLayer = L.polygon(this.s.holes.length ? [pts, ...this.s.holes] : pts, { color: c.accent, weight: 3, fillColor: c.accent, fillOpacity: 0.28, interactive: false }).addTo(this.layers);
				this.refreshArea();
			} else {
				this.areaEl.textContent = '';
			}
			this.updateContinue();
		}

		/** @param {boolean} tapped  The visitor tapped the map (rather than the address lookup). */
		async lookupBuilding(lat, lng, houseNumber = '', tapped = false) {
			this.mode = 'busy';
			const lookupId = (this.lookupId = (this.lookupId || 0) + 1);
			// Keep the current selection in case the tap lands where the map data has no building.
			const prev = this.s.outline ? { pts: this.s.outline, source: this.s.source, holes: this.s.holes, height: this.s.height } : null;
			this.setOutline(null, null);
			this.setStatus('loading', 'Finding your roof outline…');
			this.setTools([]);
			let found = null;
			try {
				found = await findBuilding(lat, lng, houseNumber);
			} catch (e) {
				found = null;
			}
			const pts = found ? found.outer : null;
			// Ignore stale results: the visitor started tracing, re-searched, or left this step.
			if (lookupId !== this.lookupId || this.mode !== 'busy' || !this.map) return;
			this.mode = 'select'; // Tapping the map now picks the building under the tap.
			const sizeTool = { label: 'Enter Home Size Instead', onClick: () => this.setMeasureMode('size') };
			const traceTool = { label: 'Trace It Myself', onClick: () => this.startTrace() };
			if (pts) {
				this.s.height = found.height || 0;
				this.setOutline(pts, 'osm', found.holes);
				this.map.fitBounds(L.polygon(pts).getBounds(), { maxZoom: 20, padding: [40, 40] });
				this.setStatus(
					'success',
					this.s.height >= TALL_BUILDING_M
						? 'Tall buildings look tilted in satellite photos, so the outline can sit a little off the roof. It marks the building’s footprint, so the roof size is still right. Use Line Up Outline to move it over the roof.'
						: 'Is the highlighted outline your roof? If not, just tap your roof on the map.'
				);
				this.setTools(this.outlineTools());
			} else if (tapped && prev) {
				// Nothing at the tapped spot: put the earlier selection back instead of losing it.
				this.s.height = prev.height || 0;
				this.setOutline(prev.pts, prev.source, prev.holes);
				this.setStatus('info', 'Our map data has no building outline where you tapped, so your earlier selection is kept. If your roof isn’t highlighted, use Trace It Myself.');
				this.setTools(this.outlineTools());
			} else if (tapped) {
				// Some homes are missing from the free map data, so tapping them can't highlight anything.
				this.setStatus(
					'error',
					'Our map data has no outline for the building you tapped. Press Trace It Myself and tap each corner of your roof, or enter your home size instead.'
				);
				this.setTools([{ ...traceTool, primary: true }, sizeTool]);
			} else {
				this.setStatus(
					'info',
					'Tap your roof on the map to select it. If nothing highlights, enter your home size instead. It’s the quickest option.'
				);
				this.setTools([{ ...sizeTool, primary: true }, traceTool]);
			}
		}

		/** Tools shown while a building outline is selected. */
		outlineTools() {
			return [
				{ label: 'Line Up Outline', onClick: () => this.startAlign() },
				{ label: 'Trace It Myself', onClick: () => this.startTrace() },
				{ label: 'Enter Home Size Instead', onClick: () => this.setMeasureMode('size') },
			];
		}

		/**
		 * Satellite photos are taken at an angle, so tall buildings lean and their roofs appear shifted from
		 * the footprint. This lets the visitor slide the outline (and its holes) over the roof they see.
		 * Moving it does not change its size.
		 */
		startAlign() {
			if (!this.s.outline || !this.map) return;
			this.mode = 'align';
			const center = L.polygon(this.s.outline).getBounds().getCenter();
			const icon = L.divIcon({ className: 'rc-move-handle', html: '<span aria-hidden="true">✥</span>', iconSize: [46, 46], iconAnchor: [23, 23] });
			const handle = L.marker(center, { icon, draggable: true, keyboard: false, autoPan: true, title: 'Drag to move the outline' }).addTo(this.layers);
			let start = null;
			let base = null;
			handle.on('dragstart', () => {
				start = handle.getLatLng();
				base = { outer: this.s.outline.map((p) => p.slice()), holes: this.s.holes.map((r) => r.map((p) => p.slice())) };
			});
			handle.on('drag', () => {
				if (!start) return;
				const now = handle.getLatLng();
				const mv = (p) => [p[0] + (now.lat - start.lat), p[1] + (now.lng - start.lng)];
				this.s.outline = base.outer.map(mv);
				this.s.holes = base.holes.map((r) => r.map(mv));
				if (this.outlineLayer) this.outlineLayer.setLatLngs(this.s.holes.length ? [this.s.outline, ...this.s.holes] : this.s.outline);
			});
			this.setStatus('info', 'Drag the ✥ handle to line the outline up with your roof. Moving it doesn’t change the roof size.');
			this.setTools([{ label: 'Done', primary: true, onClick: () => this.finishAlign() }]);
		}

		finishAlign() {
			this.mode = 'select';
			this.setOutline(this.s.outline, this.s.source, this.s.holes);
			this.setStatus('success', 'Outline lined up. If this isn’t your building, tap your roof on the map.');
			this.setTools(this.outlineTools());
		}

		onMapClick(e) {
			const { lat, lng } = e.latlng;
			if (this.mode === 'trace') {
				this.trace.push([lat, lng]);
				this.drawTrace();
			} else if (this.mode === 'select') {
				if (Geo.distM([this.s.address.lat, this.s.address.lng], [lat, lng]) > 350) {
					this.setStatus('error', 'That spot is too far from your address. Please tap your own roof.');
					return;
				}
				this.lookupBuilding(lat, lng, '', true);
			}
		}

		startTrace(msg) {
			this.mode = 'trace';
			this.trace = [];
			this.setOutline(null, null);
			this.map.doubleClickZoom.disable();
			this.setStatus('info', msg || 'Tap each corner of your roof, including the overhangs. Tap the first point again, or press Done, to finish.');
			this.setTools([
				{ label: 'Undo', onClick: () => { this.trace.pop(); this.drawTrace(); } },
				{ label: 'Clear', onClick: () => { this.trace = []; this.drawTrace(); } },
				{ label: 'Done', id: 'done', primary: true, onClick: () => this.finishTrace() },
				{ label: 'Cancel', onClick: () => this.lookupBuilding(this.s.address.lat, this.s.address.lng, this.s.address.number) },
			]);
			this.drawTrace();
		}

		drawTrace() {
			const c = this.colors();
			this.layers.clearLayers();
			if (this.trace.length) {
				if (this.trace.length >= 3) {
					L.polygon(this.trace, { stroke: false, fillColor: c.accent, fillOpacity: 0.22, interactive: false }).addTo(this.layers);
				}
				L.polyline(this.trace, { color: c.accent, weight: 3, dashArray: '6 6', interactive: false }).addTo(this.layers);
				this.trace.forEach((p, i) => {
					const m = L.circleMarker(p, {
						radius: i === 0 ? 9 : 6,
						color: '#fff',
						weight: 2,
						fillColor: i === 0 ? c.dark : c.accent,
						fillOpacity: 1,
						bubblingMouseEvents: false,
					}).addTo(this.layers);
					if (i === 0) m.on('click', () => this.finishTrace());
				});
			}
			const done = this.toolsEl.querySelector('[data-tool="done"]');
			if (done) done.disabled = this.trace.length < 3;
			this.refreshArea();
		}

		finishTrace() {
			if (this.trace.length < 3) return;
			this.mode = 'done';
			this.map.doubleClickZoom.enable();
			this.setOutline(this.trace.slice(), 'traced');
			this.setStatus('success', cfg.provider === 'auto' ? 'Roof outline saved. Choose your roof type below.' : 'Roof outline saved. Choose your roof’s steepness and material below.');
			this.setTools([{ label: 'Redo Outline', onClick: () => this.startTrace() }]);
		}

		/**
		 * @param {HTMLElement} el
		 * @param {boolean} withPitch  Free provider: ask for steepness.
		 * @param {?number} knownRise  Google provider: measured rise per 12".
		 */
		renderChoices(el, withPitch, knownRise = null) {
			const matBox = h('div', { class: 'rc-options' });
			const riseNow = () => {
				if (!withPitch) return knownRise;
				const p = (cfg.pitches || []).find((x) => x.id === this.s.pitch);
				return p ? p.rise : null;
			};
			const renderMaterials = () => {
				const list = cfg.materials || [];
				const suited = suitedFor(riseNow());
				// Until the visitor picks a roof type, preselect one that suits the slope (e.g. TPO for flat).
				if (!this.materialPicked && suited.length && !suited.some((m) => m.id === this.s.material)) this.s.material = suited[0].id;
				if (!list.some((m) => m.id === this.s.material)) this.s.material = list.length ? list[0].id : '';
				matBox.textContent = '';
				matBox.append(...list.map((m) => this.option('material', m.id, m.name, null, () => { this.materialPicked = true; })));
			};

			if (withPitch && cfg.pitches && cfg.pitches.length) {
				el.append(
					h('div', { class: 'rc-label', text: 'How steep is your roof?' }),
					h('div', { class: 'rc-options rc-options--pitch' }, cfg.pitches.map((p) => this.option('pitch', p.id, p.label, pitchIcon(p.rise), () => { renderMaterials(); this.refreshArea(); this.updateContinue(); })))
				);
			}
			if (cfg.materials.length) {
				el.append(h('div', { class: 'rc-label', text: 'Which type of roof are you interested in?' }), matBox);
				renderMaterials();
			}
		}

		option(group, id, label, icon, onPick, url) {
			return h(
				'label',
				{ class: 'rc-option' },
				h('input', {
					type: 'radio',
					name: `rc-${group}-${this.uid}`,
					value: id,
					checked: this.s[group] === id,
					onchange: () => {
						this.s[group] = id;
						if (onPick) onPick();
					},
				}),
				icon ? h('span', { class: 'rc-option-icon', html: icon }) : null,
				h('span', { class: 'rc-option-text', text: label }),
				url ? h('a', { class: 'rc-option-link', href: url, target: '_blank', rel: 'noopener', text: 'Learn more ↗' }) : null
			);
		}

		async submitOutline(errBox, skip = false) {
			errBox.textContent = '';
			const btn = this.contBtn;
			btn.disabled = true;
			btn.textContent = 'Measuring…';
			const a = this.s.address;
			const body = { lat: a.lat, lng: a.lng, address: a.label, zip: a.zip };
			if (!skip && this.s.measureMode === 'size' && this.sizeValid()) {
				body.home_sqft = this.s.homeSqft;
				body.stories = this.s.stories || 1;
				body.garage = !!this.s.garage;
				body.pitch = this.s.pitch;
			} else if (!skip && this.s.outline) {
				body.outline = this.s.outline;
				if (this.s.holes && this.s.holes.length) body.holes = this.s.holes;
				body.pitch = this.s.pitch;
				body.source = this.s.source;
			}
			try {
				const r = await api('measure', body);
				this.s.token = r.token;
				this.s.measured = r.measured;
				this.s.roof = r.roof;
				this.stepContact();
			} catch (e) {
				errBox.append(this.alert(e.message));
				this.updateContinue();
				btn.textContent = 'Continue';
			}
		}

		/* ---------------- Step 2 (google): measured roof ---------------- */

		async measureGoogle(lat, lng) {
			const a = this.s.address;
			const pinLat = lat ?? a.lat;
			const pinLng = lng ?? a.lng;
			this.setStep(1);
			this.body.append(this.spinner('Measuring your roof from satellite imagery…'));
			try {
				const r = await api('measure', { lat: pinLat, lng: pinLng, address: a.label, zip: a.zip });
				this.s.token = r.token;
				this.s.measured = r.measured;
				this.s.roof = r.roof;
				this.stepRoofGoogle(pinLat, pinLng);
			} catch (e) {
				this.body.textContent = '';
				this.body.append(this.alert(e.message), h('button', { type: 'button', class: 'rc-btn', text: 'Try Another Address', onclick: () => this.stepAddress() }));
			}
		}

		async stepRoofGoogle(pinLat, pinLng) {
			this.setStep(1);
			this.s.pin = [pinLat, pinLng];
			const r = this.s.roof;
			const c = this.colors();
			const mapEl = h('div', { class: 'rc-map' });
			const choices = h('div', { class: 'rc-choices' });
			const remeasure = h('button', { type: 'button', class: 'rc-btn rc-btn--small rc-btn--ghost', text: 'Re-measure at Pin', hidden: true });

			this.body.append(
				this.backButton(() => this.stepAddress(this.s.address.label)),
				h('h3', { class: 'rc-h', text: r ? 'We Measured Your Roof' : 'Confirm Your Home' }),
				this.addressLine(),
				h('div', { class: 'rc-map-wrap' }, mapEl),
				r ? this.stats(r) : this.alert('We couldn’t measure this roof automatically. Continue, and one of our experts will measure it and send you an accurate estimate.', 'info'),
				r && r.distance_m > 40 ? this.alert('The highlighted roof may be a nearby building. If so, drag the pin onto your roof and press “Re-measure at Pin”.', 'info') : '',
				h('div', { class: 'rc-tools' }, h('span', { class: 'rc-fine', text: 'Wrong house? Drag the pin onto your roof.' }), remeasure),
				choices,
				h('button', { type: 'button', class: 'rc-btn rc-btn--block', text: 'Continue', onclick: () => this.stepContact() })
			);
			this.renderChoices(choices, false, r ? parseInt(r.pitch, 10) : null);

			try {
				const { Map, Rectangle } = await google.maps.importLibrary('maps');
				const { Marker } = await google.maps.importLibrary('marker');
				const map = new Map(mapEl, {
					center: r && r.center ? r.center : { lat: pinLat, lng: pinLng },
					zoom: 20,
					mapTypeId: 'satellite',
					tilt: 0,
					disableDefaultUI: true,
					zoomControl: true,
					gestureHandling: 'cooperative',
				});
				if (r && r.bbox) {
					new Rectangle({ map, bounds: r.bbox, strokeColor: c.accent, strokeWeight: 3, fillColor: c.accent, fillOpacity: 0.15, clickable: false });
				}
				const marker = new Marker({ map, position: { lat: pinLat, lng: pinLng }, draggable: true });
				marker.addListener('dragend', () => {
					remeasure.hidden = false;
				});
				remeasure.addEventListener('click', () => {
					const p = marker.getPosition();
					this.measureGoogle(p.lat(), p.lng());
				});
			} catch (e) {
				mapEl.replaceWith(this.alert('The map could not be displayed, but you can still continue.', 'info'));
			}
		}

		stats(r) {
			const items = [['Roof area', `${num(r.area_sqft)} sq ft`]];
			if (r.faces !== null && r.faces !== undefined) items.push(['Roof faces', String(r.faces)]);
			items.push([r.pitch_assumed ? 'Pitch (typical, to be confirmed)' : 'Pitch', r.pitch]);
			return h(
				'div',
				{ class: 'rc-stats' },
				items.map(([k, v]) => h('div', { class: 'rc-stat' }, h('span', { class: 'rc-stat-value', text: v }), h('span', { class: 'rc-stat-label', text: k })))
			);
		}

		/* ---------------- Step 3: contact details ---------------- */

		stepContact() {
			this.setStep(2);
			this.body.append(
				this.backButton(() =>
					cfg.provider === 'google' && this.s.pin
						? this.stepRoofGoogle(this.s.pin[0], this.s.pin[1])
						: cfg.provider === 'auto' && this.s.pin && this.s.roof && this.s.roof.source === 'google_solar'
						? this.stepRoofAuto(this.s.pin[0], this.s.pin[1])
						: this.stepRoofFree(true)
				)
			);
			const errBox = h('div');
			const field = (name, label, type, autocomplete, placeholder) =>
				h('label', { class: 'rc-field' }, h('span', { text: label }), h('input', { class: 'rc-input', name, type, autocomplete, placeholder, required: true }));
			const btn = h('button', { type: 'submit', class: 'rc-btn rc-btn--block', text: 'Show My Estimate' });
			const form = h(
				'form',
				{
					class: 'rc-form',
					novalidate: true,
					onsubmit: (e) => {
						e.preventDefault();
						this.submitLead(form, btn, errBox);
					},
				},
				h(
					'div',
					{ class: 'rc-grid' },
					field('name', 'Full name', 'text', 'name', 'Jane Smith'),
					field('phone', 'Phone', 'tel', 'tel', '(555) 555-5555'),
					field('email', 'Email', 'email', 'email', 'you@example.com')
				),
				h('div', { class: 'rc-hp', 'aria-hidden': 'true' }, h('label', null, 'Website', h('input', { type: 'text', name: 'website', tabindex: '-1', autocomplete: 'off' }))),
				h('label', { class: 'rc-consent' }, h('input', { type: 'checkbox', name: 'consent' }), h('span', { text: cfg.consentText })),
				errBox,
				btn
			);

			const r = this.s.roof;
			this.body.append(
				h('h3', { class: 'rc-h', text: this.s.measured ? 'Your Estimate Is Ready' : 'Almost Done' }),
				h('p', {
					class: 'rc-sub',
					text: this.s.measured
						? `We ${r.source === 'size' ? 'estimated' : 'measured'} about ${num(r.area_sqft)} sq ft of roof. Tell us where to send your estimate.`
						: 'Tell us where our team should send your estimate.',
				}),
				form
			);
		}

		async submitLead(form, btn, errBox) {
			const v = (n) => form.elements[n].value.trim();
			let msg = '';
			if (v('name').length < 2) msg = 'Please enter your name.';
			else if (v('phone').replace(/\D/g, '').length < 10) msg = 'Please enter a valid phone number.';
			else if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(v('email'))) msg = 'Please enter a valid email address.';
			else if (!form.elements.consent.checked) msg = 'Please check the box so we can contact you about your estimate.';
			errBox.textContent = '';
			if (msg) {
				errBox.append(this.alert(msg));
				return;
			}

			btn.disabled = true;
			btn.textContent = 'Calculating…';
			try {
				const r = await api('lead', {
					token: this.s.token,
					material: this.s.material,
					name: v('name'),
					email: v('email'),
					phone: v('phone'),
					consent: true,
					website: form.elements.website.value,
					source_url: window.location.href,
				});
				this.s.name = v('name');
				this.stepResult(r);
			} catch (e) {
				errBox.append(this.alert(e.message));
				btn.disabled = false;
				btn.textContent = 'Show My Estimate';
			}
		}

		/* ---------------- Step 4: estimate ---------------- */

		stepResult(r) {
			this.setStep(3);
			const restart = h('p', { class: 'rc-center' },
				h('button', { type: 'button', class: 'rc-link', text: 'Start a new estimate', onclick: () => this.restart() })
			);
			setTimeout(() => this.body.append(restart), 0);
			const first = this.s.name.split(' ')[0];
			const cta = h(
				'div',
				{ class: 'rc-cta' },
				cfg.ctaUrl ? h('a', { class: 'rc-btn', href: cfg.ctaUrl, text: cfg.ctaLabel }) : null,
				cfg.contactUrl ? h('a', { class: 'rc-btn rc-btn--ghost', href: cfg.contactUrl, text: cfg.contactLabel }) : null
			);

			if (!r.measured || !r.estimates || !r.estimates.length) {
				this.body.append(
					h('h3', { class: 'rc-h', text: `Thanks, ${first}!` }),
					h('p', { class: 'rc-sub', text: 'One of our roofing experts will measure your roof and contact you shortly with an accurate estimate.' }),
					cta
				);
				return;
			}

			const sel = r.estimates.find((e) => e.id === r.selected) || r.estimates[0];
			const others = r.estimates.filter((e) => e !== sel);
			this.body.append(
				h('p', { class: 'rc-sub rc-center', text: `${first}, here’s your estimated roof replacement cost:` }),
				h(
					'div',
					{ class: 'rc-price' },
					h('div', { class: 'rc-price-label', text: sel.name }),
					h('div', { class: 'rc-price-range', text: `${money(sel.low)} – ${money(sel.high)}` }),
					sel.url ? h('a', { class: 'rc-price-link', href: sel.url, text: `Learn more about ${sel.name} →` }) : null
				),
				this.s.roof ? this.stats(this.s.roof) : '',
				others.length
					? h(
							'div',
							{ class: 'rc-others' },
							h('div', { class: 'rc-label', text: 'Other material options' }),
							others.map((o) =>
								h(
									'div',
									{ class: 'rc-other' },
									o.url ? h('a', { href: o.url, text: o.name }) : h('span', { text: o.name }),
									h('strong', { text: `${money(o.low)} – ${money(o.high)}` })
								)
							)
					  )
					: '',
				cta,
				h('p', { class: 'rc-disclaimer', text: cfg.disclaimer }),
				cfg.emailCopy ? h('p', { class: 'rc-fine rc-center', text: 'We’ve also emailed a copy of this estimate to you.' }) : ''
			);
		}
	}

	const boot = () => document.querySelectorAll('.roofcalc').forEach((el) => new RoofCalc(el));
	if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot);
	else boot();
})();
