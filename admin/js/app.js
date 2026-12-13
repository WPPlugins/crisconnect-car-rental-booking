/* DriveBook admin app — hash-routed views backed by the drivebook/v1 REST API. */
(function () {
	'use strict';

	const cfg = window.DriveBookAdmin || {};
	const t = cfg.i18n || {};

	const $view = document.getElementById('db-view');

	const $title = document.getElementById('db-page-title');
	const $actions = document.getElementById('db-topbar-actions');

	if (!$view) {
		return;
	}

	const esc = (s) =>
		String(s ?? '').replace(/[&<>"']/g, (c) => ({
			'&': '&amp;',
			'<': '&lt;',
			'>': '&gt;',
			'"': '&quot;',
			"'": '&#39;',
		}[c]));

	const label = (key) => t[key] || key;
	const can = (cap) => !!(cfg.caps || {})[cap];
	/** Whether a module is installed (the Pro add-on brings most of them). */
	const has = (mod) => !!(cfg.features || {})[mod];
	const cur = cfg.currency || '€';

	/* Rebase the REST URL onto the page's own origin: when wp-admin is
	   reached via a different host/port than siteurl (dev proxies, Local's
	   direct ports), an absolute rest_url() would be cross-origin and the
	   browser would strip auth cookies from fetch. */
	const restBase = (() => {
		try {
			const url = new URL(cfg.rest);
			url.protocol = window.location.protocol;
			url.host = window.location.host;
			return url.toString();
		} catch {
			return cfg.rest;
		}
	})();

	/* Shared hosting caps simultaneous database connections (a screen like
	   Settings asks for ~30 things at once and the last ones failed with
	   "Error establishing a database connection"): at most 4 requests at a time. */
	let active = 0;
	const waiting = [];
	async function limited(send) {
		if (active >= 4) {
			await new Promise((resolve) => waiting.push(resolve));
		}
		active++;
		try {
			return await send();
		} finally {
			active--;
			const next = waiting.shift();
			if (next) {
				next();
			}
		}
	}

	async function request(method, path, body) {
		const send = () => limited(() => fetch(restBase + path, {
			method,
			headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': cfg.nonce },
			body: body ? JSON.stringify(body) : undefined,
		}));
		let res = await send();
		// A read that hit a busy database is tried once more.
		if (method === 'GET' && res.status >= 500) {
			await new Promise((resolve) => setTimeout(resolve, 400));
			res = await send();
		}
		const data = res.status === 204 ? null : await res.json().catch(() => null);
		if (!res.ok) {
			throw new Error((data && data.message) || res.statusText);
		}
		return data;
	}

	async function upload(path, formData) {
		const res = await limited(() => fetch(restBase + path, {
			method: 'POST',
			headers: { 'X-WP-Nonce': cfg.nonce },
			body: formData,
		}));
		const data = await res.json().catch(() => null);
		if (!res.ok) {
			throw new Error((data && data.message) || res.statusText);
		}
		return data;
	}

	/* Private files need the auth header, so they are fetched as blobs. */
	async function fetchBlob(path) {
		const res = await limited(() => fetch(restBase + path, { headers: { 'X-WP-Nonce': cfg.nonce } }));
		if (!res.ok) {
			throw new Error(res.statusText);
		}
		return res.blob();
	}

	const api = {
		get: (p) => request('GET', p),
		post: (p, b) => request('POST', p, b),
		put: (p, b) => request('PUT', p, b),
		del: (p) => request('DELETE', p),
		patch: (p, b) => request('PATCH', p, b),
	};

	function toast(message, isError) {
		const el = document.createElement('div');
		el.className = 'db-toast' + (isError ? ' db-toast--error' : '');
		el.textContent = message;
		document.body.appendChild(el);
		setTimeout(() => el.remove(), message.length > 90 ? 9000 : 3500); // long warnings need time to be read
	}

	/* Mirrors the REST controller's meta definition. */
	const FIELDS = [
		{ key: 'brand', type: 'text' },
		{ key: 'model', type: 'text' },
		{ key: 'plate', type: 'text' },
		{ key: 'year', type: 'number' },
		{ key: 'transmission', type: 'select', options: ['manual', 'automatic'] },
		{ key: 'fuel', type: 'select', options: ['petrol', 'diesel', 'hybrid', 'electric'] },
		{ key: 'seats', type: 'number' },
		{ key: 'doors', type: 'number' },
		{ key: 'luggage', type: 'number' },
		{ key: 'daily_rate', type: 'price' },
		{ key: 'rate_tiers', type: 'text', placeholder: '4:45, 8:40' },
		{ key: 'deposit', type: 'price' },
		// Their labels live under field_<key>: "summary" and "description" are already used elsewhere.
		{ key: 'group', type: 'text', labelKey: 'field_group' },
		{ key: 'summary', type: 'text', full: true, labelKey: 'field_summary' },
		{ key: 'features', type: 'longtext', labelKey: 'field_features' },
		{ key: 'description', type: 'longtext', labelKey: 'field_description' },
		{ key: 'vehicle_status', type: 'select', options: ['available', 'cleaning', 'maintenance', 'inactive'], group: 'ops' },
		{ key: 'mileage', type: 'number', group: 'ops' },
		{ key: 'next_service_km', type: 'number', group: 'ops' },
		{ key: 'color', type: 'text', group: 'ops' },
		{ key: 'vin', type: 'text', group: 'ops' },
		{ key: 'insurance_expiry', type: 'date', group: 'ops' },
		{ key: 'inspection_expiry', type: 'date', group: 'ops' },
		{ key: 'acquisition_date', type: 'date', group: 'ops' },
		{ key: 'acquisition_price', type: 'price', group: 'ops', cap: 'drivebook_finance' },
	];

	const visibleFields = () => FIELDS.filter((f) => !f.cap || can(f.cap));

	/* ---------- Vehicle modal ---------- */

	function closeModal() {
		const overlay = document.querySelector('.db-overlay');
		if (overlay) {
			overlay.remove();
		}
	}

	function vehicleModal(vehicle, categories, onSaved) {
		closeModal();

		const v = vehicle || { name: '', meta: {}, categories: [] };
		const catIds = (v.categories || []).map((c) => c.id);

		const fieldHtml = (f) => {
			const val = v.meta[f.key] || '';
			if (f.type === 'select') {
				const opts = f.options
					.map((o) => `<option value="${o}"${val === o ? ' selected' : ''}>${esc(label(f.key === 'vehicle_status' && o === 'cleaning' ? 'awaitingWash' : o))}</option>`)
					.join('');
				return `<label class="db-field"><span>${esc(label(f.key))}</span><select name="${f.key}">${opts}</select></label>`;
			}
			if (f.type === 'longtext') {
				const ph = f.placeholder ? ` placeholder="${esc(f.placeholder)}"` : '';
				return `<label class="db-field db-field--wide"><span>${esc(label(f.labelKey || f.key))}</span><textarea name="${f.key}" rows="4"${ph}>${esc(val)}</textarea></label>`;
			}
			const type = f.type === 'text' || f.type === 'date' ? f.type : 'number';
			const attrs = type === 'number' ? ` min="0" step="${f.type === 'price' ? '0.01' : '1'}"` : '';
			const ph = f.placeholder ? ` placeholder="${esc(f.placeholder)}"` : '';
			return `<label class="db-field${f.full ? ' db-field--wide' : ''}"><span>${esc(label(f.labelKey || f.key))}</span><input type="${type}" name="${f.key}" value="${esc(val)}"${attrs}${ph}></label>`;
		};
		const fieldsHtml = visibleFields().filter((f) => !f.group).map(fieldHtml).join('');
		const opsHtml = visibleFields().filter((f) => f.group === 'ops').map(fieldHtml).join('');
		let galleryIds = (v.gallery || []).map((g) => g.id);
		const galleryThumbs = {};
		(v.gallery || []).forEach((g) => { galleryThumbs[g.id] = g.thumb; });

		const catsHtml = categories.length
			? categories
				.map((c) => `<label class="db-check"><input type="checkbox" name="categories" value="${c.id}"${catIds.includes(c.id) ? ' checked' : ''}> ${esc(c.name)}</label>`)
				.join('')
			: `<span class="db-muted">${esc(t.noCategories)}</span>`;

		const overlay = document.createElement('div');
		overlay.className = 'db-overlay';
		overlay.innerHTML = `
			<div class="db-modal">
				<h2>${esc(v.id ? t.editVehicle : t.newVehicle)}</h2>
				<form id="db-vehicle-form">
					<div class="db-field db-field--full"><span>${esc(t.photo)}</span>
						<div class="db-photo">
							<img id="db-photo-preview" src="${esc(v.thumbnail || '')}" alt=""${v.thumbnail ? '' : ' hidden'}>
							<input type="hidden" name="thumbnail_id" value="${v.thumbnail_id || ''}">
							<button type="button" class="db-btn db-btn--ghost db-btn--sm" id="db-photo-choose">${esc(t.choosePhoto)}</button>
							<button type="button" class="db-btn db-btn--danger db-btn--sm" id="db-photo-remove"${v.thumbnail ? '' : ' hidden'}>${esc(t.removePhoto)}</button>
						</div>
					</div>
					<div class="db-field db-field--full"><span>${esc(t.gallery)}</span>
						<div class="db-gallery" id="db-gallery"></div>
						<div><button type="button" class="db-btn db-btn--ghost db-btn--sm" id="db-gallery-add">+ ${esc(t.addPhotos)}</button></div>
					</div>
					<label class="db-field db-field--full"><span>${esc(t.vehicleName)} *</span>
						<input type="text" name="name" value="${esc(v.name)}" required></label>
					<div class="db-form-grid">${fieldsHtml}</div>
					<h3 class="db-form-section">${esc(t.operational)}</h3>
					<div class="db-form-grid">${opsHtml}</div>
					<div class="db-field db-field--full"><span>${esc(t.categories)}</span>
						<div class="db-checks">${catsHtml}</div>
						<div class="db-add-cat">
							<input type="text" id="db-new-cat" placeholder="${esc(t.newCategory)}">
							<button type="button" class="db-btn db-btn--ghost db-btn--sm" id="db-add-cat-btn">+</button>
						</div>
					</div>
					<div class="db-modal-actions">
						<button type="button" class="db-btn db-btn--ghost" data-close>${esc(t.cancel)}</button>
						<button type="submit" class="db-btn">${esc(t.save)}</button>
					</div>
				</form>
			</div>`;

		overlay.addEventListener('click', (e) => {
			if (e.target === overlay || e.target.closest('[data-close]')) {
				closeModal();
			}
		});

		// Vehicle photo via the WordPress media library.
		const photoInput = overlay.querySelector('input[name="thumbnail_id"]');
		const photoPreview = overlay.querySelector('#db-photo-preview');
		const photoRemove = overlay.querySelector('#db-photo-remove');
		let mediaFrame = null;

		overlay.querySelector('#db-photo-choose').addEventListener('click', () => {
			if (!window.wp || !window.wp.media) {
				return;
			}
			if (!mediaFrame) {
				mediaFrame = window.wp.media({
					title: t.choosePhoto,
					multiple: false,
					library: { type: 'image' },
				});
				mediaFrame.on('select', () => {
					const att = mediaFrame.state().get('selection').first().toJSON();
					photoInput.value = att.id;
					photoPreview.src = (att.sizes && att.sizes.medium && att.sizes.medium.url) || att.url;
					photoPreview.hidden = false;
					photoRemove.hidden = false;
				});
			}
			mediaFrame.open();
		});

		photoRemove.addEventListener('click', () => {
			photoInput.value = '0';
			photoPreview.hidden = true;
			photoRemove.hidden = true;
		});

		// Photo gallery: several images picked at once, removable one by one.
		const galleryBox = overlay.querySelector('#db-gallery');
		const renderGallery = () => {
			galleryBox.innerHTML = galleryIds.length
				? galleryIds.map((id) => `<span class="db-gallery-item" data-id="${id}"><img src="${esc(galleryThumbs[id] || '')}" alt=""><button type="button" aria-label="${esc(t.removePhoto)}">×</button></span>`).join('')
				: '';
			galleryBox.querySelectorAll('.db-gallery-item button').forEach((btn) => {
				btn.addEventListener('click', () => {
					const id = parseInt(btn.parentElement.dataset.id, 10);
					galleryIds = galleryIds.filter((g) => g !== id);
					renderGallery();
				});
			});
		};
		renderGallery();
		let galleryFrame = null;

		overlay.querySelector('#db-gallery-add').addEventListener('click', () => {
			if (!window.wp || !window.wp.media) {
				return;
			}
			if (!galleryFrame) {
				galleryFrame = window.wp.media({
					title: t.addPhotos,
					multiple: 'add',
					library: { type: 'image' },
				});
				galleryFrame.on('select', () => {
					galleryFrame.state().get('selection').toJSON().forEach((att) => {
						if (!galleryIds.includes(att.id)) {
							galleryIds.push(att.id);
							galleryThumbs[att.id] = (att.sizes && att.sizes.thumbnail && att.sizes.thumbnail.url) || att.url;
						}
					});
					renderGallery();
				});
			}
			galleryFrame.open();
		});

		overlay.querySelector('#db-add-cat-btn').addEventListener('click', async () => {
			const input = overlay.querySelector('#db-new-cat');
			const name = input.value.trim();
			if (!name) {
				return;
			}
			try {
				const cat = await api.post('vehicle-categories', { name });
				const wrap = overlay.querySelector('.db-checks');
				const placeholder = wrap.querySelector('.db-muted');
				if (placeholder) {
					placeholder.remove();
				}
				const check = document.createElement('label');
				check.className = 'db-check';
				check.innerHTML = `<input type="checkbox" name="categories" value="${cat.id}" checked> ${esc(cat.name)}`;
				wrap.appendChild(check);
				categories.push(cat);
				input.value = '';
			} catch (err) {
				toast(err.message, true);
			}
		});

		overlay.querySelector('#db-vehicle-form').addEventListener('submit', async (e) => {
			e.preventDefault();
			const form = e.target;
			const payload = {
				name: form.name.value.trim(),
				meta: {},
				categories: [...form.querySelectorAll('input[name="categories"]:checked')].map((i) => parseInt(i.value, 10)),
			};
			if (photoInput.value !== '') {
				payload.thumbnail_id = parseInt(photoInput.value, 10);
			}
			visibleFields().forEach((f) => {
				payload.meta[f.key] = form[f.key].value;
			});
			payload.gallery = galleryIds;

			try {
				if (v.id) {
					await api.put('vehicles/' + v.id, payload);
				} else {
					await api.post('vehicles', payload);
				}
				closeModal();
				toast(t.saved);
				onSaved();
			} catch (err) {
				toast(err.message, true);
			}
		});

		document.body.appendChild(overlay);
		overlay.querySelector('input[name="name"]').focus();
	}

	/* ---------- Booking modal ---------- */

	const STATUSES = ['pending', 'confirmed', 'active', 'completed', 'cancelled'];

	function fmtDate(s) {
		if (!s) {
			return '—';
		}
		const [date, time] = s.split(' ');
		const [y, m, d] = date.split('-');
		return `${d}/${m}/${y} ${(time || '').slice(0, 5)}`;
	}

	const toLocalInput = (s) => (s ? s.replace(' ', 'T').slice(0, 16) : '');

	function bookingModal(booking, vehicles, locations, extras, priceTypes, onSaved) {
		closeModal();

		const b = booking || { customer: {}, status: 'pending', notes: '' };

		const vehicleOpts = [`<option value="">${esc(t.selectVehicle)}</option>`]
			.concat(vehicles.map((v) =>
				`<option value="${v.id}"${b.vehicle_id === v.id ? ' selected' : ''}>${esc(v.name)}${v.meta.plate ? ' · ' + esc(v.meta.plate) : ''}</option>`))
			.join('');

		const statusOpts = STATUSES
			.map((s) => `<option value="${s}"${(b.status || 'pending') === s ? ' selected' : ''}>${esc(label(s))}</option>`)
			.join('');

		const locationOpts = (selected) => ['<option value="">—</option>']
			.concat(locations.map((l) =>
				`<option value="${l.id}"${selected === l.id ? ' selected' : ''}>${esc(l.name)}</option>`))
			.join('');

		const locationFields = locations.length ? `
						<label class="db-field"><span>${esc(t.pickupLocation)}</span><select name="pickup_location">${locationOpts(b.pickup_location)}</select></label>
						<label class="db-field"><span>${esc(t.returnLocation)}</span><select name="return_location">${locationOpts(b.return_location)}</select></label>` : '';
		const addressFields = `
						<label class="db-field"><span>${esc(t.pickupAddress)}</span><input type="text" name="pickup_address" value="${esc(b.pickup_address || '')}" maxlength="190" placeholder="${esc(t.addressPlaceholder)}"></label>
						<label class="db-field"><span>${esc(t.returnAddress)}</span><input type="text" name="return_address" value="${esc(b.return_address || '')}" maxlength="190" placeholder="${esc(t.addressPlaceholder)}"></label>`;

		const fareField = priceTypes.length ? `
						<label class="db-field"><span>${esc(t.fare)}</span><select name="price_type">
							<option value="0">${esc(t.defaultLabel)}</option>
							${priceTypes.map((p) =>
								`<option value="${p.id}"${b.price_type && b.price_type.id === p.id ? ' selected' : ''}>${esc(p.name)}</option>`).join('')}
						</select></label>` : '';

		const bookedExtraIds = (b.extras || []).map((x) => x.id);
		const extrasField = extras.length ? `
					<div class="db-field db-field--full"><span>${esc(t.extras)}</span>
						<div class="db-checks">${extras.map((x) =>
							`<label class="db-check"><input type="checkbox" name="extras" value="${x.id}"${bookedExtraIds.includes(x.id) ? ' checked' : ''}> ${esc(x.name)} · ${x.price.toFixed(2)} ${esc(cur)}${x.price_type === 'per_day' ? '/' + esc(t.day) : ''}</label>`).join('')}</div>
					</div>` : '';

		const overlay = document.createElement('div');
		overlay.className = 'db-overlay';
		overlay.innerHTML = `
			<div class="db-modal">
				<h2>${esc(b.id ? `${t.editBooking} #${b.id}${b.created ? ' · ' + fmtDate(b.created).slice(0, 10) : ''}` : t.newBooking)}</h2>
				<form id="db-booking-form">
					<div class="db-form-grid">
						<label class="db-field"><span>${esc(t.vehicle)} *</span><select name="vehicle_id" required>${vehicleOpts}</select></label>
						<label class="db-field"><span>${esc(t.status)}</span><select name="status">${statusOpts}</select></label>
						<label class="db-field"><span>${esc(t.pickup)} *</span><input type="datetime-local" name="pickup" value="${toLocalInput(b.pickup)}" required></label>
						<label class="db-field"><span>${esc(t.return)} *</span><input type="datetime-local" name="return" value="${toLocalInput(b.return)}" required></label>${locationFields}${addressFields}${fareField}
						<label class="db-field"${has('coupons') ? '' : ' hidden'}><span>${esc(t.couponCode)}</span><input type="text" name="coupon" value="${esc(b.coupon ? b.coupon.code : '')}" style="text-transform:uppercase" autocomplete="off"></label>
						<label class="db-field" data-partner-field hidden><span>${esc(t.partner)}</span><select name="partner_id"><option value="0">${esc(t.noPartner)}</option></select><small class="db-muted" data-commission></small></label>
					</div>${extrasField}
					<div id="db-quote" class="db-quote" hidden></div>
					<div class="db-form-grid">
						<label class="db-field"><span>${esc(t.agreedTotal)} (${esc(cur)})</span><input type="number" name="agreed_total" min="0" step="0.01" value="${b.id ? Number(b.total || 0).toFixed(2) : ''}" placeholder="${esc(t.agreedTotalAuto)}"><small class="db-muted" data-agreed-hint></small></label>
						<div class="db-field"><span>&nbsp;</span><button type="button" class="db-btn db-btn--ghost db-btn--sm" data-use-calculated hidden></button></div>
					</div>
					<div class="db-form-grid">
						<label class="db-field"><span>${esc(t.customerName)} *</span><input type="text" name="customer_name" value="${esc(b.customer.name || '')}" required></label>
						<label class="db-field"><span>${esc(t.email)}</span><input type="email" name="customer_email" value="${esc(b.customer.email || '')}"></label>
						<label class="db-field"><span>${esc(t.phone)}</span><input type="text" name="customer_phone" value="${esc(b.customer.phone || '')}"></label>
						<label class="db-field"><span>${esc(t.nif)}</span><input type="text" name="customer_nif" value="${esc(b.customer.nif || '')}"></label>
						<label class="db-field db-field--full"><span>${esc(t.address)}</span><input type="text" name="customer_address" value="${esc(b.customer.address || '')}"></label>
						<label class="db-field"><span>${esc(t.idDocument)}</span><input type="text" name="customer_id_document" value="${esc(b.customer.id_document || '')}"></label>
						<label class="db-field"><span>${esc(t.idDocumentExpiry)}</span><input type="date" name="customer_id_document_expiry" value="${esc(b.customer.id_document_expiry || '')}"></label>
						<label class="db-field"><span>${esc(t.idDocumentIssuer)}</span><input type="text" name="customer_id_document_issuer" value="${esc(b.customer.id_document_issuer || '')}"></label>
						<label class="db-field"><span>${esc(t.birthPlace)}</span><input type="text" name="customer_birth_place" value="${esc(b.customer.birth_place || '')}"></label>
					</div>
					<div class="db-form-grid">
						<label class="db-field"><span>${esc(t.arrivalFlight)}</span><input type="text" name="flight" value="${esc(b.flight || '')}" maxlength="12" placeholder="TP1689" style="text-transform:uppercase"></label>
						<label class="db-field"><span>${esc(t.customerLanguage)}</span><select name="language">${[['pt', t.langPt], ['en', t.langEn], ['fr', t.langFr]].map(([code, name]) => `<option value="${code}"${(b.language || cfg.language) === code ? ' selected' : ''}>${esc(name)}</option>`).join('')}</select></label>
					</div>
					<label class="db-field db-field--full"><span>${esc(t.notes)}</span><textarea name="notes" rows="2">${esc(b.notes || '')}</textarea></label>
					<div id="db-drivers-section" class="db-subsection"></div>
					${b.id ? '<div id="db-booking-contract" class="db-subsection"></div><div id="db-booking-payments" class="db-subsection"></div><div id="db-booking-invoices" class="db-subsection"></div><div id="db-booking-damages" class="db-subsection"></div><div id="db-booking-docs" class="db-subsection"></div><div id="db-booking-emails" class="db-subsection"></div>' : ''}
					${b.id && !cfg.pro ? `<p class="db-muted" style="margin:10px 0 0">${esc(t.proBookingHint)} <a href="${esc(cfg.proUrls.booking)}" target="_blank" rel="noopener">CrisConnect Car Rental Pro</a></p>` : ''}
					<div class="db-modal-actions">
						<button type="button" class="db-btn db-btn--ghost" data-close>${esc(t.cancel)}</button>
						<button type="submit" class="db-btn">${esc(t.save)}</button>
					</div>
				</form>
			</div>`;

		const form = overlay.querySelector('#db-booking-form');
		const quoteBox = overlay.querySelector('#db-quote');
		const F = (n) => form.elements[n];
		const useCalcBtn = overlay.querySelector('[data-use-calculated]');
		const agreedHint = overlay.querySelector('[data-agreed-hint]');
		let calculated = null;

		// The agreed total stays as it is unless staff choose the calculated price.
		function syncAgreed() {
			const typed = F('agreed_total').value;
			const differs = calculated !== null && typed !== '' && Math.abs(parseFloat(typed) - calculated) > 0.004;
			useCalcBtn.hidden = !differs;
			useCalcBtn.textContent = differs ? `${t.useCalculated} (${calculated.toFixed(2)} ${cur})` : '';
			agreedHint.textContent = differs ? t.agreedTotalKept : (typed === '' ? t.agreedTotalAutoHelp : '');
		}
		useCalcBtn.addEventListener('click', () => {
			F('agreed_total').value = calculated.toFixed(2);
			syncAgreed();
		});
		F('agreed_total').addEventListener('input', syncAgreed);

		async function updateQuote() {
			const vid = F('vehicle_id').value;
			const pickup = F('pickup').value;
			const ret = F('return').value;

			if (!vid || !pickup || !ret) {
				quoteBox.hidden = true;
				return;
			}

			quoteBox.hidden = false;
			quoteBox.className = 'db-quote';
			quoteBox.textContent = t.checkingAvailability;

			const locParams = locations.length
				? `&pickup_location=${F('pickup_location').value || 0}&return_location=${F('return_location').value || 0}`
				: '';
			const extrasCsv = [...form.querySelectorAll('input[name="extras"]:checked')].map((i) => i.value).join(',');
			const fareParam = priceTypes.length ? `&price_type=${F('price_type').value || 0}` : '';
			const couponParam = F('coupon').value.trim() ? `&coupon=${encodeURIComponent(F('coupon').value.trim())}` : '';

			try {
				const q = await api.get(
					`quote?vehicle_id=${vid}&pickup=${encodeURIComponent(pickup)}&return=${encodeURIComponent(ret)}${b.id ? '&exclude=' + b.id : ''}${locParams}&extras=${extrasCsv}${fareParam}${couponParam}`
				);
				calculated = typeof q.total === 'number' ? q.total : null;
				syncAgreed();
				if (q.available) {
					quoteBox.className = 'db-quote db-quote--ok';
					let text = `${t.available} — ${q.days} × ${q.daily_rate.toFixed(2)} ${cur}`;
					if (q.discount) {
						text += ` − ${q.discount.percent}%`;
					}
					if (q.price_type) {
						text += ` + ${q.price_type.name}`;
					}
					if (q.one_way_fee) {
						text += ` + ${q.one_way_fee.toFixed(2)} ${cur} ${t.oneWay}`;
					}
					if (q.extras_total) {
						text += ` + ${q.extras_total.toFixed(2)} ${cur} ${t.extras.toLowerCase()}`;
					}
					text += ` = ${q.total.toFixed(2)} ${cur}`;
					if (q.tax) {
						text += ` (${String(q.tax.name).replace(`${q.tax.rate}%`, '').trim()} ${q.tax.rate}% ${t.included})`;
					}
					if (q.coupon) {
						text += ` · ${t.couponCode} ${q.coupon.code}: −${q.coupon.amount.toFixed(2)} ${cur}`;
					}
					if (q.deposit) {
						text += ` · ${t.deposit}: ${q.deposit.toFixed(2)} ${cur}`;
					}
					quoteBox.textContent = text + (q.coupon_error ? ` · ⚠ ${q.coupon_error}` : '');
				} else {
					quoteBox.className = 'db-quote db-quote--bad';
					quoteBox.textContent = t.unavailable;
				}
			} catch (err) {
				quoteBox.className = 'db-quote db-quote--bad';
				quoteBox.textContent = err.message;
			}
		}

		['vehicle_id', 'pickup', 'return', 'coupon']
			.concat(locations.length ? ['pickup_location', 'return_location'] : [])
			.concat(priceTypes.length ? ['price_type'] : [])
			.forEach((n) => F(n).addEventListener('change', updateQuote));
		form.querySelectorAll('input[name="extras"]').forEach((cb) => cb.addEventListener('change', updateQuote));

		overlay.addEventListener('click', (e) => {
			if (e.target === overlay || e.target.closest('[data-close]')) {
				closeModal();
			}
		});

		form.addEventListener('submit', async (e) => {
			e.preventDefault();

			const payload = {
				vehicle_id: parseInt(F('vehicle_id').value, 10),
				pickup: F('pickup').value.replace('T', ' '),
				return: F('return').value.replace('T', ' '),
				pickup_location: locations.length ? parseInt(F('pickup_location').value, 10) || 0 : 0,
				return_location: locations.length ? parseInt(F('return_location').value, 10) || 0 : 0,
				extras: [...form.querySelectorAll('input[name="extras"]:checked')].map((i) => parseInt(i.value, 10)),
				price_type: priceTypes.length ? parseInt(F('price_type').value, 10) || 0 : 0,
				status: F('status').value,
				coupon: F('coupon').value.trim(),
				notes: F('notes').value,
				flight: F('flight').value.trim(),
				pickup_address: F('pickup_address').value.trim(),
				return_address: F('return_address').value.trim(),
				language: F('language').value,
				total: F('agreed_total').value === '' ? null : parseFloat(F('agreed_total').value),
				customer: {
					name: F('customer_name').value.trim(),
					email: F('customer_email').value.trim(),
					phone: F('customer_phone').value.trim(),
					nif: F('customer_nif').value.trim(),
					address: F('customer_address').value.trim(),
					id_document: F('customer_id_document').value.trim(),
					id_document_expiry: F('customer_id_document_expiry').value,
					id_document_issuer: F('customer_id_document_issuer').value.trim(),
					birth_place: F('customer_birth_place').value.trim(),
				},
			};

			if (!overlay.querySelector('[data-partner-field]').hidden) {
				payload.partner_id = parseInt(F('partner_id').value, 10) || 0;
			}

			try {
				if (b.id) {
					await api.put('bookings/' + b.id, payload);
				} else {
					await api.post('bookings', payload);
				}
				closeModal();
				toast(t.saved);
				onSaved();
			} catch (err) {
				toast(err.message, true);
			}
		});

		document.body.appendChild(overlay);
		updateQuote();
		renderDriversSection(overlay.querySelector('#db-drivers-section'), b);
		fillPartnerField(overlay.querySelector('[data-partner-field]'), b);

		if (b.id) {
			renderContractSection(overlay.querySelector('#db-booking-contract'), b, onSaved);
			renderPaymentsSection(overlay.querySelector('#db-booking-payments'), b.id);
			renderInvoicesSection(overlay.querySelector('#db-booking-invoices'), b.id);
			renderDamagesSection(overlay.querySelector('#db-booking-damages'), b.vehicle_id, b.id);
			renderDocumentsSection(overlay.querySelector('#db-booking-docs'), 'booking', b.id);
			overlay.querySelector('#db-booking-emails').innerHTML = `<h3>${esc(t.emailsSent)}</h3>` + ((b.emails || []).length
				? `<ul class="db-list">${b.emails.map((e) => `<li>${esc(new Date(e.at.replace(' ', 'T')).toLocaleString(LOCALE, { dateStyle: 'short', timeStyle: 'short' }))} · ${esc(e.subject)} · ${esc(e.to)}${e.sent ? '' : ` · <strong>${esc(t.emailFailed)}</strong>`}</li>`).join('')}</ul>`
				: `<p class="db-muted">${esc(t.noEmailsSent)}</p>`);
		}
	}

	function vehicleStatusBadge(status) {
		const s = status || 'available';
		return `<span class="db-vstatus db-vstatus--${esc(s)}">${esc(label(s === 'cleaning' ? 'awaitingWash' : s))}</span>`;
	}

	function alertText(a) {
		if (a.type === 'damage') {
			return `${t.alert_damage}: ${a.value}`;
		}
		if (a.type === 'service') {
			return `${t.alert_service}: ${t.serviceAt} ${Number(a.value).toLocaleString(LOCALE)} km`;
		}
		return `${t['alert_' + a.type]}: ${a.level === 'danger' ? t.expired : t.expiresOn} ${fmtDate(a.value)}`;
	}

	function alertIcons(alerts) {
		return (alerts || []).map((a) =>
			` <span class="db-alert db-alert--${esc(a.level)}" title="${esc(alertText(a))}">⚠</span>`).join('');
	}

	const toLocalDT = (s) => (s ? s.replace(' ', 'T').slice(0, 16) : '');

	async function vehicleDetailModal(vehicleId, onChanged) {
		closeModal();

		const [v, history] = await Promise.all([
			api.get('vehicles/' + vehicleId),
			api.get(`vehicles/${vehicleId}/history`),
		]);

		const canMaint = can('drivebook_maintenance');
		const canMoney = can('drivebook_finance');
		const photos = [v.thumbnail].concat((v.gallery || []).map((g) => g.thumb)).filter(Boolean);
		const info = (key, value) => (value ? `<div><span class="db-muted">${esc(label(key))}</span><br>${value}</div>` : '');

		const historyHtml = history.length
			? `<ul class="db-timeline">${history.map((h) => `
				<li class="db-timeline--${esc(h.kind)}">
					<span class="db-timeline-date">${fmtDate(h.date)}</span>
					<span>${esc({ booking: t.rental, maintenance: t.maintenanceShort, damage: t.damagesShort }[h.kind] || h.kind)}${h.title ? ' · ' + esc(h.title) : ''}
					<span class="db-muted">· ${esc(label((h.kind === 'damage' ? 'dst_' : '') + h.status))}${h.amount && (h.kind === 'booking' || canMoney) ? ' · ' + h.amount.toFixed(2) + ' ' + esc(cur) : ''}</span></span>
				</li>`).join('')}</ul>`
			: `<p class="db-muted">${esc(t.noVehicleHistory)}</p>`;

		const overlay = document.createElement('div');
		overlay.className = 'db-overlay';
		overlay.innerHTML = `
			<div class="db-modal db-modal--wide">
				<div class="db-vfile-head">
					<div>
						<h2 style="margin-bottom:4px">${esc(v.name)}</h2>
						<div>${v.meta.plate ? `<span class="db-plate">${esc(v.meta.plate)}</span> ` : ''}${vehicleStatusBadge(v.meta.vehicle_status)}</div>
					</div>
					<button type="button" class="db-btn db-btn--ghost db-btn--sm" data-close>${esc(t.cancel)}</button>
				</div>
				${photos.length ? `<div class="db-vfile-photos">${photos.map((src) => `<img src="${esc(src)}" alt="">`).join('')}</div>` : ''}
				${(v.alerts || []).length ? `<div class="db-vfile-alerts">${v.alerts.map((a) => `<div class="db-alert-row db-alert-row--${esc(a.level)}">⚠ ${esc(alertText(a))}</div>`).join('')}</div>` : ''}
				<div class="db-subsection">
					<h3>${esc(t.operational)}</h3>
					<div class="db-vfile-info">
						${canMaint ? `
							<label class="db-field"><span>${esc(t.vehicle_status)}</span><select data-op="status">${['available', 'cleaning', 'maintenance', 'inactive'].map((x) => `<option value="${x}"${x === v.meta.vehicle_status ? ' selected' : ''}>${esc(label(x === 'cleaning' ? 'awaitingWash' : x))}</option>`).join('')}</select></label>
							<label class="db-field"><span>${esc(t.mileage)}</span><input type="number" data-op="mileage" min="0" value="${esc(v.meta.mileage || '')}"></label>
							<div class="db-field"><span>&nbsp;</span><button type="button" class="db-btn db-btn--sm" data-op-save>${esc(t.saveOperational)}</button></div>`
							: info('mileage', v.meta.mileage ? Number(v.meta.mileage).toLocaleString(LOCALE) + ' km' : '')}
						${info('next_service_km', v.meta.next_service_km ? Number(v.meta.next_service_km).toLocaleString(LOCALE) + ' km' : '')}
						${info('insurance_expiry', v.meta.insurance_expiry ? fmtDate(v.meta.insurance_expiry) : '')}
						${info('inspection_expiry', v.meta.inspection_expiry ? fmtDate(v.meta.inspection_expiry) : '')}
						${info('color', esc(v.meta.color || ''))}
						${info('vin', esc(v.meta.vin || ''))}
						${info('acquisition_date', v.meta.acquisition_date ? fmtDate(v.meta.acquisition_date) : '')}
						${canMoney ? info('acquisition_price', v.meta.acquisition_price ? Number(v.meta.acquisition_price).toFixed(2) + ' ' + esc(cur) : '') : ''}
					</div>
				</div>
				<div class="db-subsection" id="db-vfile-maintenance"></div>
				${can('drivebook_finance') ? '<div class="db-subsection" id="db-vfile-finance"></div>' : ''}
				<div class="db-subsection" id="db-vfile-damages"></div>
				<div class="db-subsection" id="db-vfile-docs"></div>
				<div class="db-subsection">
					<h3>${esc(t.vehicleHistory)}</h3>
					${historyHtml}
				</div>
			</div>`;

		overlay.addEventListener('click', (e) => {
			if (e.target === overlay || e.target.closest('[data-close]')) {
				closeModal();
				onChanged();
			}
		});

		const reopen = () => vehicleDetailModal(vehicleId, onChanged);
		const opSave = overlay.querySelector('[data-op-save]');

		if (opSave) {
			opSave.addEventListener('click', async () => {
				try {
					await api.patch(`vehicles/${vehicleId}/operational`, {
						status: overlay.querySelector('[data-op="status"]').value,
						mileage: overlay.querySelector('[data-op="mileage"]').value,
					});
					toast(t.saved);
					reopen();
				} catch (err) {
					toast(err.message, true);
				}
			});
		}

		document.body.appendChild(overlay);
		renderMaintenanceSection(overlay.querySelector('#db-vfile-maintenance'), vehicleId, reopen);
		renderDamagesSection(overlay.querySelector('#db-vfile-damages'), vehicleId);
		if (can('drivebook_finance')) {
			renderVehicleFinance(overlay.querySelector('#db-vfile-finance'), vehicleId);
		}
		renderDocumentsSection(overlay.querySelector('#db-vfile-docs'), 'vehicle', vehicleId, { title: t.vehicleDocuments, category: 'insurance' });
	}

	// Dates and numbers follow the admin language WordPress sets on <html>, not the browser's.
	const LOCALE = document.documentElement.lang || undefined;
	const money = (n) => `${Number(n || 0).toLocaleString(LOCALE, { minimumFractionDigits: 2, maximumFractionDigits: 2 })} ${cur}`;
	const signed = (n) => `<span class="${n < 0 ? 'db-neg' : 'db-pos'}">${money(n)}</span>`;
	const pct = (n) => (n === null || n === undefined ? '—' : `${Number(n).toLocaleString(LOCALE, { maximumFractionDigits: 1 })}%`);

	function downloadCsv(filename, header, rows) {
		const cell = (v) => {
			const s = String(v ?? '');
			return /[";\n]/.test(s) ? `"${s.replace(/"/g, '""')}"` : s;
		};
		// Semicolons + BOM so Excel in Portuguese opens it in columns with accents intact.
		const csv = '﻿' + [header].concat(rows).map((r) => r.map(cell).join(';')).join('\n');
		const url = URL.createObjectURL(new Blob([csv], { type: 'text/csv;charset=utf-8' }));
		const a = document.createElement('a');
		a.href = url;
		a.download = filename;
		document.body.appendChild(a);
		a.click();
		a.remove();
		setTimeout(() => URL.revokeObjectURL(url), 5000);
	}

	const isoDate = (d) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;

	/* ---------- Drivers (inside the booking modal) ---------- */

	async function renderDriversSection(container, booking) {
		if (!booking.id) {
			container.innerHTML = `<h3>${esc(t.drivers)}</h3><p class="db-muted">${esc(t.saveBookingFirst)}</p>`;
			return;
		}

		const drivers = await api.get(`bookings/${booking.id}/drivers`);

		container.innerHTML = `
			<h3>${esc(t.drivers)}</h3>
			<p class="db-muted" style="margin:0 0 8px">${esc(t.driversHelp)}</p>
			${drivers.length ? `<ul class="db-driver-list">${drivers.map((d) => `
				<li data-id="${d.id}">
					<span><strong>${esc(d.full_name)}</strong>${d.is_primary ? ` <span class="db-badge">${esc(t.primaryDriver)}</span>` : ''}<br>
					<span class="db-muted">${esc(t.licenseNumber)}: ${esc(d.license_number)}${d.license_issue_date ? ' · ' + esc(t.licenseIssued) + ': ' + esc(d.license_issue_date) : (d.license_expiry ? ' · ' + esc(t.licenseExpiry) + ': ' + esc(d.license_expiry) : '')}</span></span>
					<button type="button" class="db-btn db-btn--danger db-btn--sm" data-remove>${esc(t.delete)}</button>
				</li>`).join('')}</ul>` : `<p class="db-muted">${esc(t.noDrivers)}</p>`}
			<div class="db-driver-form">
				<input type="text" data-f="full_name" placeholder="${esc(t.name)} *">
				<input type="text" data-f="license_number" placeholder="${esc(t.licenseNumber)} *">
				<label class="db-inline-date"><small>${esc(t.licenseIssued)}</small><input type="date" data-f="license_issue_date"></label>
				<label class="db-inline-date"><small>${esc(t.birthDate)}</small><input type="date" data-f="birth_date"></label>
				<label class="db-check"><input type="checkbox" data-f="is_primary"${drivers.length ? '' : ' checked'}> ${esc(t.primaryDriver)}</label>
				<button type="button" class="db-btn db-btn--ghost db-btn--sm" data-add>+ ${esc(t.addDriver)}</button>
			</div>`;

		// Not a <form>: it lives inside the booking form and must not submit it.
		const field = (name) => container.querySelector(`[data-f="${name}"]`);

		container.querySelector('[data-add]').addEventListener('click', async () => {
			try {
				await api.post(`bookings/${booking.id}/drivers`, {
					full_name: field('full_name').value.trim(),
					license_number: field('license_number').value.trim(),
					license_issue_date: field('license_issue_date').value,
					birth_date: field('birth_date').value,
					is_primary: field('is_primary').checked,
				});
				renderDriversSection(container, booking);
			} catch (err) {
				toast(err.message, true);
			}
		});

		container.querySelectorAll('li[data-id] [data-remove]').forEach((btn) => {
			btn.addEventListener('click', async () => {
				try {
					await api.del('drivers/' + btn.closest('li').dataset.id);
					renderDriversSection(container, booking);
				} catch (err) {
					toast(err.message, true);
				}
			});
		});
	}

	/* ---------- Customer modal ---------- */

	async function customerModal(customerId, onSaved) {
		closeModal();

		const c = customerId ? await api.get('customers/' + customerId) : { history: [] };

		const input = (name, label, type = 'text') =>
			`<label class="db-field"><span>${esc(label)}</span><input type="${type}" name="${name}" value="${esc(c[name] || '')}"></label>`;

		const history = (c.history || []).length
			? `<table class="db-table db-table--compact"><tbody>${c.history.map((h) => `
				<tr>
					<td class="db-muted">#${h.id}</td>
					<td>${esc(h.vehicle_name || '—')}</td>
					<td>${fmtDate(h.pickup)} → ${fmtDate(h.return)}</td>
					<td>${h.total.toFixed(2)} ${esc(cur)}</td>
					<td><span class="db-status db-status--${esc(h.status)}">${esc(label(h.status))}</span></td>
				</tr>`).join('')}</tbody></table>`
			: `<p class="db-muted">${esc(t.noHistory)}</p>`;

		const overlay = document.createElement('div');
		overlay.className = 'db-overlay';
		overlay.innerHTML = `
			<div class="db-modal db-modal--wide">
				<h2>${esc(c.id ? c.name : t.newCustomer)}</h2>
				<form id="db-customer-form">
					<div class="db-form-grid">
						${input('name', t.name + ' *')}
						${input('email', t.email, 'email')}
						${input('phone', t.phone)}
						${input('nif', t.nif)}
						${input('address', t.address)}
						${input('country', t.country)}
						${input('birth_date', t.birthDate, 'date')}
						${input('id_document', t.idDocument)}
						${input('id_document_expiry', t.idDocumentExpiry, 'date')}
						${input('id_document_issuer', t.idDocumentIssuer)}
						${input('birth_place', t.birthPlace)}
						${input('license_number', t.licenseNumber)}
						${input('license_issue_date', t.licenseIssued, 'date')}
						${input('license_expiry', t.licenseExpiry, 'date')}
					</div>
					<label class="db-field db-field--full"><span>${esc(t.notes)}</span><textarea name="notes" rows="2">${esc(c.notes || '')}</textarea></label>
					${c.id ? `<div class="db-subsection"><h3>${esc(t.history)}</h3>${history}</div><div class="db-subsection" id="db-customer-docs"></div>` : ''}
					<div class="db-modal-actions">
						${c.id ? `<button type="button" class="db-btn db-btn--danger" data-delete style="margin-right:auto">${esc(t.delete)}</button>` : ''}
						<button type="button" class="db-btn db-btn--ghost" data-close>${esc(t.cancel)}</button>
						<button type="submit" class="db-btn">${esc(t.save)}</button>
					</div>
				</form>
			</div>`;

		overlay.addEventListener('click', (e) => {
			if (e.target === overlay || e.target.closest('[data-close]')) {
				closeModal();
			}
		});

		const form = overlay.querySelector('#db-customer-form');

		form.addEventListener('submit', async (e) => {
			e.preventDefault();
			const payload = {};
			['name', 'email', 'phone', 'nif', 'address', 'country', 'birth_date', 'id_document', 'id_document_expiry', 'id_document_issuer', 'birth_place', 'license_number', 'license_issue_date', 'license_expiry', 'notes']
				.forEach((n) => { payload[n] = form.elements[n].value.trim(); });
			try {
				if (c.id) {
					await api.put('customers/' + c.id, payload);
				} else {
					await api.post('customers', payload);
				}
				closeModal();
				toast(t.saved);
				onSaved();
			} catch (err) {
				toast(err.message, true);
			}
		});

		const deleteBtn = form.querySelector('[data-delete]');
		if (deleteBtn) {
			deleteBtn.addEventListener('click', async () => {
				if (!window.confirm(t.confirmDeleteCustomer)) {
					return;
				}
				try {
					await api.del('customers/' + c.id);
					closeModal();
					toast(t.customerDeleted);
					onSaved();
				} catch (err) {
					toast(err.message, true);
				}
			});
		}

		document.body.appendChild(overlay);

		if (c.id) {
			renderDocumentsSection(overlay.querySelector('#db-customer-docs'), 'customer', c.id, { category: 'id_document' });
		}
	}

	/* ---------- First-run setup ---------- */

	async function removeDemoData(onDone) {
		if (!window.confirm(t.confirmRemoveDemo)) {
			return;
		}
		try {
			await api.del('setup/demo');
			toast(t.demoRemoved);
		} catch (err) {
			toast(err.message, true);
		}
		onDone();
	}

	/** Replaces the demo bookings with a fresh set dated around today. */
	async function refreshDemoData(onDone) {
		if (!window.confirm(t.confirmRefreshDemo)) {
			return;
		}
		try {
			await api.post('setup/demo/refresh');
			toast(t.demoRefreshed);
		} catch (err) {
			toast(err.message, true);
		}
		onDone();
	}

	/** Company logo picker (WordPress media library); returns a getter for the chosen ID. */
	function bindLogoPicker(root, initialId, key = 'logo') {
		let logoId = initialId || 0;
		const preview = root.querySelector(`[data-${key}-preview]`);
		const remove = root.querySelector(`[data-${key}-remove]`);
		root.querySelector(`[data-${key}-pick]`).addEventListener('click', () => {
			const frame = window.wp.media({ title: key === 'stamp' ? t.chooseStamp : t.chooseLogo, library: { type: 'image' }, multiple: false });
			frame.on('select', () => {
				const a = frame.state().get('selection').first().toJSON();
				logoId = a.id;
				preview.innerHTML = `<img src="${esc((a.sizes && a.sizes.medium ? a.sizes.medium.url : a.url))}" alt="">`;
				remove.hidden = false;
			});
			frame.open();
		});
		remove.addEventListener('click', () => {
			logoId = 0;
			preview.innerHTML = `<span class="db-muted">${esc(key === 'stamp' ? t.noStamp : t.noLogo)}</span>`;
			remove.hidden = true;
		});
		return () => logoId;
	}

	// Lessor's signature or company stamp, printed on the contract next to the customer's signature.
	const stampPickerHtml = (co) => `
		<div class="db-field db-field--full"><span>${esc(t.companyStamp)}</span>
			<div class="db-logo-row">
				<div class="db-logo-preview" data-stamp-preview>${co.stamp_url ? `<img src="${esc(co.stamp_url)}" alt="">` : `<span class="db-muted">${esc(t.noStamp)}</span>`}</div>
				<button type="button" class="db-btn db-btn--ghost db-btn--sm" data-stamp-pick>${esc(t.chooseStamp)}</button>
				<button type="button" class="db-btn db-btn--ghost db-btn--sm" data-stamp-remove${co.stamp_id ? '' : ' hidden'}>${esc(t.removeLogo)}</button>
			</div>
			<small class="db-muted">${esc(t.companyStampHelp)}</small>
		</div>`;

	const logoPickerHtml = (co) => `
		<div class="db-field db-field--full"><span>${esc(t.companyLogo)}</span>
			<div class="db-logo-row">
				<div class="db-logo-preview" data-logo-preview>${co.logo_url ? `<img src="${esc(co.logo_url)}" alt="">` : `<span class="db-muted">${esc(t.noLogo)}</span>`}</div>
				<button type="button" class="db-btn db-btn--ghost db-btn--sm" data-logo-pick>${esc(t.chooseLogo)}</button>
				<button type="button" class="db-btn db-btn--ghost db-btn--sm" data-logo-remove${co.logo_id ? '' : ' hidden'}>${esc(t.removeLogo)}</button>
			</div>
			<small class="db-muted">${esc(t.companyLogoHelp)}</small>
		</div>`;

	/** Booking page chooser shared by the wizard and the settings. */
	function bookingPageHtml(st) {
		return `
			${st.booking_page
				? `<p>✓ ${esc(t.bookingPageIs)} <a href="${esc(st.booking_page.url)}" target="_blank" rel="noopener"><strong>${esc(st.booking_page.title)}</strong></a></p>`
				: `<p class="db-muted">${esc(t.bookingPageNone)}</p>`}
			<div class="db-inline-actions">
				<select data-page>
					<option value="0">${esc(t.bookingPageCreate)}</option>
					${st.pages.map((p) => `<option value="${p.id}"${st.booking_page && st.booking_page.id === p.id ? ' selected' : ''}>${esc(p.title)}</option>`).join('')}
				</select>
				<button type="button" class="db-btn db-btn--ghost db-btn--sm" data-page-save>${esc(st.booking_page ? t.bookingPageChange : t.bookingPageUse)}</button>
			</div>
			<small class="db-muted">${esc(t.bookingPageHelp)}</small>`;
	}

	function bindBookingPage(root, onSaved) {
		root.querySelector('[data-page-save]').addEventListener('click', async () => {
			try {
				await api.post('setup/booking-page', { page_id: parseInt(root.querySelector('[data-page]').value, 10) || 0 });
				toast(t.saved);
				onSaved();
			} catch (err) {
				toast(err.message, true);
			}
		});
	}

	/* ---------- Public booking form fields (Settings → General) ---------- */

	/** Key for a booking website outside WordPress: shown once, when it is created. */
	function renderSiteKey(container, s) {
		const box = document.createElement('div');
		box.style.marginTop = '18px';
		const draw = (isSet, key = '') => {
			box.innerHTML = `
				<h3>${esc(t.siteKeyTitle)}</h3>
				<p class="db-muted" style="margin:4px 0 10px">${esc(t.siteKeyHelp)}</p>
				${key ? `<p><code style="user-select:all;word-break:break-all">${esc(key)}</code></p><p class="db-muted">${esc(t.siteKeyOnce)}</p>` : `<p class="db-muted">${esc(isSet ? t.siteKeySet : t.siteKeyNone)}</p>`}
				<button type="button" class="db-btn db-btn--ghost db-btn--sm" data-new-key>${esc(isSet || key ? t.siteKeyReplace : t.siteKeyCreate)}</button>`;
		};
		draw(!!s.site_key_set);
		container.appendChild(box);
		box.addEventListener('click', async (e) => {
			if (!e.target.closest('[data-new-key]') || (s.site_key_set && !window.confirm(t.siteKeyConfirm))) {
				return;
			}
			try {
				const r = await api.post('settings/site-key', {});
				s.site_key_set = true;
				draw(true, r.key);
			} catch (err) {
				toast(err.message, true);
			}
		});
	}

	async function renderBookingFormPanel(container, s) {
		const st = await api.get('setup');
		const bf = s.booking_form;
		const modes = [['off', t.fieldOff], ['optional', t.fieldOptional], ['required', t.fieldRequired]];
		container.innerHTML = `
			<h3>${esc(t.bookingFormTitle)}</h3>
			<p class="db-muted" style="margin:4px 0 12px">${esc(t.bookingFormHelp)}</p>
			<form class="db-settings-form" data-bf>
				<div class="db-form-grid">
					${Object.entries(s.booking_form_fields).map(([key, label]) => `
						<label class="db-field"><span>${esc(label)}</span>
							<select data-bf-field="${key}">${modes.map(([m, text]) => `<option value="${m}"${bf.fields[key] === m ? ' selected' : ''}>${esc(text)}</option>`).join('')}</select></label>`).join('')}
				</div>
				<label class="db-check"><input type="checkbox" data-bf-terms${bf.terms ? ' checked' : ''}> ${esc(t.requireTerms)}</label>
				<label class="db-field"><span>${esc(t.termsPage)}</span>
					<select data-bf-page><option value="0">${esc(t.termsPageNone)}</option>${st.pages.map((p) => `<option value="${p.id}"${bf.terms_page === p.id ? ' selected' : ''}>${esc(p.title)}</option>`).join('')}</select></label>
				<label class="db-field"><span>${esc(t.accentColor)}</span>
					<span style="display:flex;gap:10px;align-items:center"><input type="color" data-bf-accent value="${esc(bf.accent || '#2456e6')}" style="width:56px;height:34px;padding:2px">
					<label class="db-check" style="margin:0"><input type="checkbox" data-bf-accent-default${bf.accent ? '' : ' checked'}> ${esc(t.accentDefault)}</label></span>
					<small class="db-muted">${esc(t.accentHelp)}</small></label>
				<div><button type="submit" class="db-btn">${esc(t.save)}</button></div>
			</form>`;
		container.querySelector('[data-bf-accent]').addEventListener('input', () => { container.querySelector('[data-bf-accent-default]').checked = false; });
		container.querySelector('[data-bf]').addEventListener('submit', async (e) => {
			e.preventDefault();
			try {
				await api.post('settings/booking-form', {
					fields: Object.fromEntries([...container.querySelectorAll('[data-bf-field]')].map((el) => [el.dataset.bfField, el.value])),
					terms: container.querySelector('[data-bf-terms]').checked,
					terms_page: parseInt(container.querySelector('[data-bf-page]').value, 10) || 0,
					accent: container.querySelector('[data-bf-accent-default]').checked ? '' : container.querySelector('[data-bf-accent]').value,
				});
				toast(t.saved);
			} catch (err) {
				toast(err.message, true);
			}
		});
	}

	/* ---------- Emails panel (Settings) ---------- */

	async function renderEmailsPanel(container) {
		const e = await api.get('settings/emails');
		const toggle = (key, text, hoursKey) => `
			<div class="db-email-row">
				<label class="db-check"><input type="checkbox" data-e="${key}"${e[key] ? ' checked' : ''}> ${esc(text)}</label>
				${hoursKey ? `<span class="db-email-hours"><input type="number" data-e="${hoursKey}" value="${e[hoursKey]}" min="1" max="168"> ${esc(t.hoursBefore)}</span>` : ''}
			</div>`;

		container.innerHTML = `
			<div class="db-panel db-panel--pad">
				<h3>${esc(t.emailsTitle)}</h3>
				<p class="db-muted" style="margin:4px 0 14px">${esc(t.emailsHelp)}</p>
				<div class="db-email-row"><label class="db-check"><input type="checkbox" checked disabled> ${esc(t.emailRequest)}</label></div>
				${toggle('confirmed', t.emailConfirmed)}
				${toggle('cancelled', t.emailCancelled)}
				${toggle('pickup_reminder', t.emailPickupReminder, 'pickup_hours')}
				${toggle('return_reminder', t.emailReturnReminder, 'return_hours')}
				${has('contracts') ? toggle('contract_reminder', t.emailContractReminder) : ''}
				<hr class="db-sep">
				<div class="db-form-grid">
					<label class="db-field"><span>${esc(t.emailColor)}</span><input type="color" data-e="color" value="${esc(e.color)}" style="height:42px;padding:4px"></label>
					<label class="db-field"><span>${esc(t.emailFooter)}</span><input type="text" data-e="footer" value="${esc(e.footer)}" placeholder="${esc(t.emailFooterPlaceholder)}"></label>
				</div>
				<small class="db-muted">${esc(t.emailLogoHelp)}</small>
				<div class="db-head-actions" style="margin-top:14px">
					<button type="button" class="db-btn db-btn--ghost" data-test>${esc(t.sendTestEmail)}</button>
					<button type="button" class="db-btn" data-save>${esc(t.save)}</button>
				</div>
			</div>`;

		const save = async () => {
			const payload = {};
			container.querySelectorAll('[data-e]').forEach((el) => {
				payload[el.dataset.e] = el.type === 'checkbox' ? el.checked : (el.type === 'number' ? parseInt(el.value, 10) || 24 : el.value.trim());
			});
			await api.put('settings/emails', payload);
		};

		container.querySelector('[data-save]').addEventListener('click', async () => {
			try {
				await save();
				toast(t.saved);
			} catch (err) {
				toast(err.message, true);
			}
		});
		container.querySelector('[data-test]').addEventListener('click', async () => {
			const to = window.prompt(t.testEmailPrompt, e.test_to);
			if (!to) {
				return;
			}
			try {
				await save();
				await api.post('settings/emails/test', { to });
				toast(t.testEmailSent.replace('%s', to));
			} catch (err) {
				toast(err.message, true);
			}
		});
	}

	/** Free version: what DriveBook Pro adds. */
	function renderProPanel(container) {
		const items = ['proContracts', 'proInvoicing', 'proPayments', 'proOperations', 'proReports', 'proPartners', 'proTeam', 'proDocs', 'proExtras'];
		container.innerHTML = `
			<div class="db-panel db-panel--pad">
				<h3>CrisConnect Car Rental Pro</h3>
				<p class="db-muted" style="margin:4px 0 14px">${esc(t.proIntro)}</p>
				<ul class="db-pro-list">${items.map((k) => `<li>${esc(t[k])}</li>`).join('')}</ul>
				<a class="db-btn" href="${esc(cfg.proUrls.settings)}" target="_blank" rel="noopener">${esc(t.proLearnMore)}</a>
			</div>`;
	}

	/* ---------- Locations panel (Settings) ---------- */

	async function renderLocationsPanel(container) {
		const locations = await api.get('locations');
		let editingId = 0;

		const rows = locations.map((l) => `
			<tr data-id="${l.id}">
				<td><strong>${esc(l.name)}</strong></td>
				<td class="db-muted">${esc(l.address) || '—'}${l.address_required ? `<br><span class="db-badge">${esc(t.addressRequired)}</span>` : ''}</td>
				<td>${l.one_way_fee ? l.one_way_fee.toFixed(2) + ' ' + esc(cur) : '—'}</td>
				<td class="db-row-actions">
					<button class="db-btn db-btn--ghost db-btn--sm" data-edit>${esc(t.edit)}</button>
					<button class="db-btn db-btn--danger db-btn--sm" data-delete>${esc(t.delete)}</button>
				</td>
			</tr>`).join('');

		container.innerHTML = `
			<div class="db-panel">
				<div class="db-panel--pad" style="padding-bottom:0">
					<h3>${esc(t.locations)}</h3>
					<p class="db-muted" style="margin:4px 0 12px">${esc(t.oneWayFeeHelp)}</p>
				</div>
				${locations.length ? `
				<table class="db-table">
					<thead><tr><th>${esc(t.name)}</th><th>${esc(t.address)}</th><th>${esc(t.oneWayFee)}</th><th></th></tr></thead>
					<tbody>${rows}</tbody>
				</table>` : ''}
				<form id="db-location-form" class="db-loc-form">
					<input type="text" name="name" placeholder="${esc(t.name)} *" required>
					<input type="text" name="address" placeholder="${esc(t.address)}">
					<input type="number" name="one_way_fee" placeholder="${esc(t.oneWayFee)}" min="0" step="0.01">
					<input type="number" name="latitude" placeholder="${esc(t.latitude)}" step="any" style="width:130px">
					<input type="number" name="longitude" placeholder="${esc(t.longitude)}" step="any" style="width:130px">
					<textarea name="description" rows="2" placeholder="${esc(t.description)}" class="db-loc-wide"></textarea>
					<label class="db-check db-loc-wide"><input type="checkbox" name="address_required"> ${esc(t.addressRequiredHelp)}</label>
					${locations.length ? `
					<div class="db-loc-wide">
						<small class="db-muted">${esc(t.dropoffs)}</small>
						<div class="db-checks" style="margin-top:6px">${locations.map((o) =>
							`<label class="db-check"><input type="checkbox" name="dropoffs" value="${o.id}"> ${esc(o.name)}</label>`).join('')}</div>
					</div>` : ''}
					<button type="submit" class="db-btn db-btn--sm">${esc(t.add)}</button>
				</form>
			</div>`;

		const form = container.querySelector('#db-location-form');
		const submitBtn = form.querySelector('button[type="submit"]');

		form.addEventListener('submit', async (e) => {
			e.preventDefault();
			const payload = {
				name: form.elements.name.value.trim(),
				address: form.elements.address.value.trim(),
				one_way_fee: parseFloat(form.elements.one_way_fee.value) || 0,
				latitude: form.elements.latitude.value === '' ? null : parseFloat(form.elements.latitude.value),
				longitude: form.elements.longitude.value === '' ? null : parseFloat(form.elements.longitude.value),
				description: form.elements.description.value.trim(),
				dropoffs: [...form.querySelectorAll('input[name="dropoffs"]:checked')].map((i) => parseInt(i.value, 10)),
				address_required: form.elements.address_required.checked,
			};
			try {
				if (editingId) {
					await api.put('locations/' + editingId, payload);
				} else {
					await api.post('locations', payload);
				}
				toast(t.saved);
				renderLocationsPanel(container);
			} catch (err) {
				toast(err.message, true);
			}
		});

		container.querySelectorAll('tr[data-id]').forEach((tr) => {
			const location = locations.find((l) => l.id === parseInt(tr.dataset.id, 10));
			tr.querySelector('[data-edit]').addEventListener('click', () => {
				editingId = location.id;
				form.elements.name.value = location.name;
				form.elements.address.value = location.address;
				form.elements.one_way_fee.value = location.one_way_fee || '';
				form.elements.latitude.value = location.latitude ?? '';
				form.elements.longitude.value = location.longitude ?? '';
				form.elements.description.value = location.description || '';
				form.elements.address_required.checked = !!location.address_required;
				form.querySelectorAll('input[name="dropoffs"]').forEach((cb) => {
					cb.checked = location.dropoffs.includes(parseInt(cb.value, 10));
				});
				submitBtn.textContent = t.save;
				form.elements.name.focus();
			});
			tr.querySelector('[data-delete]').addEventListener('click', async () => {
				if (!window.confirm(t.confirmDeleteLocation)) {
					return;
				}
				try {
					await api.del('locations/' + location.id);
					renderLocationsPanel(container);
				} catch (err) {
					toast(err.message, true);
				}
			});
		});

		if (locations.length) {
			await renderPairFees(container, locations);
			renderOutOfHours(container, locations);
			renderDateFee(container, locations);
			renderFeePromo(container, locations);
		}
	}

	/** Location fee promotion: a lower fee when pickup and return are at chosen locations, for bookings made until a date, optionally only through some partners. */
	async function renderFeePromo(container, locations) {
		const [o, partners] = await Promise.all([api.get('locations/fee-promo'), api.get('partners').catch(() => [])]);
		const panel = document.createElement('div');
		panel.className = 'db-panel db-panel--pad';
		panel.style.marginTop = '16px';
		const checks = (name, list, chosen) => list.map((x) =>
			`<label class="db-check"><input type="checkbox" name="${name}" value="${x.id}"${chosen.includes(x.id) ? ' checked' : ''}> ${esc(x.name)}</label>`).join('');
		panel.innerHTML = `
			<h3>${esc(t.fpTitle)}</h3>
			<p class="db-muted" style="margin:4px 0 12px">${esc(t.fpHelp)}</p>
			<form>
				<label class="db-check"><input type="checkbox" name="enabled"${o.enabled ? ' checked' : ''}> ${esc(t.fpEnabled)}</label>
				<div class="db-form-grid">
					<label class="db-field"><span>${esc(t.fpAmount)} (${esc(cur)})</span><input type="number" name="amount" min="0" step="0.01" value="${o.amount}"></label>
					<label class="db-field"><span>${esc(t.fpMinDays)}</span><input type="number" name="min_days" min="0" step="1" value="${o.min_days || ''}"></label>
					<label class="db-field"><span>${esc(t.fpUntil)}</span><input type="date" name="until" value="${esc(o.until)}"></label>
				</div>
				<div style="margin:12px 0"><small class="db-muted">${esc(t.fpLocations)}</small><div class="db-checks" style="margin-top:6px">${checks('locations', locations, o.locations)}</div></div>
				${partners.length ? `<div style="margin:12px 0"><small class="db-muted">${esc(t.fpPartners)}</small><div class="db-checks" style="margin-top:6px">${checks('partners', partners, o.partners)}</div></div>` : ''}
				<button type="submit" class="db-btn db-btn--sm">${esc(t.save)}</button>
			</form>`;
		container.appendChild(panel);
		panel.querySelector('form').addEventListener('submit', async (e) => {
			e.preventDefault();
			const f = e.target;
			const ids = (name) => [...f.querySelectorAll(`input[name="${name}"]:checked`)].map((i) => parseInt(i.value, 10));
			try {
				await api.put('locations/fee-promo', {
					enabled: f.enabled.checked, amount: parseFloat(f.amount.value) || 0, min_days: parseInt(f.min_days.value, 10) || 0,
					until: f.until.value, locations: ids('locations'), partners: ids('partners'),
				});
				toast(t.saved);
			} catch (err) {
				toast(err.message, true);
			}
		});
	}

	/** Out-of-hours fee: pickup and/or return inside a time window (may cross midnight). Added to the location fee. */
	async function renderOutOfHours(container, locations) {
		const [o, vehicles] = await Promise.all([api.get('locations/out-of-hours'), api.get('vehicles')]);
		const panel = document.createElement('div');
		panel.className = 'db-panel db-panel--pad';
		panel.style.marginTop = '16px';
		const checks = (name, list, chosen, text) => list.map((x) =>
			`<label class="db-check"><input type="checkbox" name="${name}" value="${x.id}"${chosen.includes(x.id) ? ' checked' : ''}> ${esc(text(x))}</label>`).join('');
		const num = (name, value) => `<label class="db-field"><span>${esc(t['ooh_' + name])}</span><input type="number" name="${name}" min="0" step="0.01" value="${value || ''}"></label>`;
		panel.innerHTML = `
			<h3>${esc(t.oohTitle)}</h3>
			<p class="db-muted" style="margin:4px 0 12px">${esc(t.oohHelp)}</p>
			<form>
				<label class="db-check"><input type="checkbox" name="enabled"${o.enabled ? ' checked' : ''}> ${esc(t.oohEnabled)}</label>
				<div class="db-form-grid">
					<label class="db-field"><span>${esc(t.ooh_from)}</span><input type="time" name="from" value="${esc(o.from)}"></label>
					<label class="db-field"><span>${esc(t.ooh_to)}</span><input type="time" name="to" value="${esc(o.to)}"></label>
					${num('pickup', o.pickup)}${num('return', o.return)}${num('max', o.max)}
				</div>
				<div style="margin:12px 0"><small class="db-muted">${esc(t.oohLocations)}</small><div class="db-checks" style="margin-top:6px">${checks('locations', locations, o.locations, (l) => l.name)}</div></div>
				<div style="margin:12px 0"><small class="db-muted">${esc(t.oohVehicles)}</small><div class="db-checks" style="margin-top:6px">${checks('vehicles', vehicles, o.vehicles, (v) => v.name)}</div></div>
				<button type="submit" class="db-btn db-btn--sm">${esc(t.save)}</button>
			</form>`;
		container.appendChild(panel);
		panel.querySelector('form').addEventListener('submit', async (e) => {
			e.preventDefault();
			const f = e.target;
			const ids = (name) => [...f.querySelectorAll(`input[name="${name}"]:checked`)].map((i) => parseInt(i.value, 10));
			try {
				await api.put('locations/out-of-hours', {
					enabled: f.enabled.checked, from: f.from.value, to: f.to.value,
					pickup: parseFloat(f.pickup.value) || 0, return: parseFloat(f.return.value) || 0, max: parseFloat(f.max.value) || 0,
					locations: ids('locations'), vehicles: ids('vehicles'),
				});
				toast(t.saved);
			} catch (err) {
				toast(err.message, true);
			}
		});
	}

	/** Special-dates fee: pickup and/or return on listed days (day/month, every year). Added to the location fee. */
	async function renderDateFee(container, locations) {
		const [o, vehicles] = await Promise.all([api.get('locations/date-fee'), api.get('vehicles')]);
		const panel = document.createElement('div');
		panel.className = 'db-panel db-panel--pad';
		panel.style.marginTop = '16px';
		const checks = (name, list, chosen) => list.map((x) =>
			`<label class="db-check"><input type="checkbox" name="${name}" value="${x.id}"${chosen.includes(x.id) ? ' checked' : ''}> ${esc(x.name)}</label>`).join('');
		const num = (name, value) => `<label class="db-field"><span>${esc(t['ooh_' + name])}</span><input type="number" name="${name}" min="0" step="0.01" value="${value || ''}"></label>`;
		const shown = o.dates.map((d) => d.split('-').reverse().join('/')).join(', ');
		panel.innerHTML = `
			<h3>${esc(t.dfTitle)}</h3>
			<p class="db-muted" style="margin:4px 0 12px">${esc(t.dfHelp)}</p>
			<form>
				<label class="db-check"><input type="checkbox" name="enabled"${o.enabled ? ' checked' : ''}> ${esc(t.dfEnabled)}</label>
				<label class="db-field"><span>${esc(t.dfDates)}</span><textarea name="dates" rows="2" placeholder="24/12, 25/12, 26/12, 31/12, 01/01">${esc(shown)}</textarea></label>
				<div class="db-form-grid">${num('pickup', o.pickup)}${num('return', o.return)}${num('max', o.max)}</div>
				<div style="margin:12px 0"><small class="db-muted">${esc(t.oohLocations)}</small><div class="db-checks" style="margin-top:6px">${checks('locations', locations, o.locations)}</div></div>
				<div style="margin:12px 0"><small class="db-muted">${esc(t.oohVehicles)}</small><div class="db-checks" style="margin-top:6px">${checks('vehicles', vehicles, o.vehicles)}</div></div>
				<button type="submit" class="db-btn db-btn--sm">${esc(t.save)}</button>
			</form>`;
		container.appendChild(panel);
		panel.querySelector('form').addEventListener('submit', async (e) => {
			e.preventDefault();
			const f = e.target;
			const ids = (name) => [...f.querySelectorAll(`input[name="${name}"]:checked`)].map((i) => parseInt(i.value, 10));
			// "24/12" or "24-12" → "12-24"
			const dates = f.dates.value.split(/[\s,;]+/).filter(Boolean).map((d) => {
				const [day, month] = d.split(/[\/.-]/);
				return `${String(month || '').padStart(2, '0')}-${String(day || '').padStart(2, '0')}`;
			});
			try {
				const saved = await api.put('locations/date-fee', {
					enabled: f.enabled.checked, dates,
					pickup: parseFloat(f.pickup.value) || 0, return: parseFloat(f.return.value) || 0, max: parseFloat(f.max.value) || 0,
					locations: ids('locations'), vehicles: ids('vehicles'),
				});
				f.dates.value = saved.dates.map((d) => d.split('-').reverse().join('/')).join(', ');
				toast(t.saved);
			} catch (err) {
				toast(err.message, true);
			}
		});
	}

	/** Fees between two locations (e.g. Funchal → Funchal 20 €): they replace the return location's fee for that pair. */
	async function renderPairFees(container, locations) {
		let fees = await api.get('locations/fees');
		const panel = document.createElement('div');
		panel.className = 'db-panel db-panel--pad';
		panel.style.marginTop = '16px';
		container.appendChild(panel);
		const options = (sel) => locations.map((l) => `<option value="${l.id}"${l.id === sel ? ' selected' : ''}>${esc(l.name)}</option>`).join('');

		const draw = () => {
			panel.innerHTML = `
				<h3>${esc(t.pairFees)}</h3>
				<p class="db-muted" style="margin:4px 0 12px">${esc(t.pairFeesHelp)}</p>
				${fees.length ? `<table class="db-table"><thead><tr><th>${esc(t.pairFrom)}</th><th>${esc(t.pairTo)}</th><th>${esc(t.oneWayFee)}</th><th>${esc(t.pairBothWays)}</th><th></th></tr></thead><tbody>
				${fees.map((f, i) => `<tr data-i="${i}">
					<td><select data-k="from">${options(f.from)}</select></td>
					<td><select data-k="to">${options(f.to)}</select></td>
					<td><input type="number" data-k="amount" min="0" step="0.01" value="${f.amount}" style="width:100px"> ${esc(cur)}</td>
					<td><input type="checkbox" data-k="both_ways"${f.both_ways ? ' checked' : ''}></td>
					<td><button type="button" class="db-btn db-btn--danger db-btn--sm" data-remove>${esc(t.delete)}</button></td>
				</tr>`).join('')}</tbody></table>` : ''}
				<div style="display:flex;gap:8px;margin-top:12px">
					<button type="button" class="db-btn db-btn--ghost db-btn--sm" data-add>+ ${esc(t.pairAdd)}</button>
					<button type="button" class="db-btn db-btn--sm" data-save>${esc(t.save)}</button>
				</div>`;
		};
		const read = () => [...panel.querySelectorAll('tr[data-i]')].map((tr) => ({
			from: parseInt(tr.querySelector('[data-k="from"]').value, 10),
			to: parseInt(tr.querySelector('[data-k="to"]').value, 10),
			amount: parseFloat(tr.querySelector('[data-k="amount"]').value) || 0,
			both_ways: tr.querySelector('[data-k="both_ways"]').checked,
		}));
		draw();
		panel.addEventListener('click', async (e) => {
			if (e.target.closest('[data-add]')) {
				fees = [...read(), { from: locations[0].id, to: locations[0].id, amount: 0, both_ways: true }];
				draw();
			} else if (e.target.closest('[data-remove]')) {
				const i = parseInt(e.target.closest('tr').dataset.i, 10);
				fees = read().filter((_, j) => j !== i);
				draw();
			} else if (e.target.closest('[data-save]')) {
				try {
					fees = await api.put('locations/fees', { fees: read() });
					draw();
					toast(t.saved);
				} catch (err) {
					toast(err.message, true);
				}
			}
		});
	}

	/* ---------- Company & contract panel (Settings) ---------- */

	function renderCompanyPanel(container, s) {
		const co = s.company || {};
		const input = (name, labelText, value, type = 'text') =>
			`<label class="db-field"><span>${esc(labelText)}</span><input type="${type}" data-co="${name}" value="${esc(value || '')}"></label>`;

		container.innerHTML = `
			<div class="db-panel db-panel--pad">
				<h3>${esc(t.companyTitle)}</h3>
				<p class="db-muted" style="margin:4px 0 12px">${esc(t.companyHelp)}</p>
				<div class="db-form-grid">
					${input('name', t.companyName, co.name)}
					${input('nif', t.nif, co.nif)}
					${input('address', t.address, co.address)}
					${input('phone', t.phone, co.phone)}
					${input('email', t.email, co.email, 'email')}
					<label class="db-field"><span>${esc(t.contractPrefix)}</span><input type="text" data-prefix value="${esc(s.contract_prefix)}" maxlength="10"></label>
				</div>
				${logoPickerHtml(co)}
				${has('contracts') ? stampPickerHtml(co) : ''}
				<label class="db-field db-field--full"><span>${esc(t.contractTerms)}</span>
					<textarea data-terms rows="10">${esc(s.contract_terms)}</textarea></label>
				<label class="db-field db-field--full"><span>${esc(t.contractTermsEn)}</span>
					<textarea data-terms-en rows="6" placeholder="${esc(t.contractTermsEnHelp)}">${esc(s.contract_terms_en || '')}</textarea></label>
				<label class="db-field db-field--full"><span>${esc(t.contractTermsFr)}</span>
					<textarea data-terms-fr rows="6" placeholder="${esc(t.contractTermsEnHelp)}">${esc(s.contract_terms_fr || '')}</textarea></label>
				${has('contracts') ? `
				<h3 style="margin-top:18px">${esc(t.extSettingsTitle)}</h3>
				<label class="db-check"><input type="checkbox" data-ext-signature${s.extension_signature === false ? '' : ' checked'}> ${esc(t.extSettingsSignature)}</label>
				<label class="db-field db-field--full"><span>${esc(t.extSettingsNote)}</span>
					<input type="text" data-ext-note value="${esc(s.extension_note || '')}" placeholder="${esc(t.extSettingsNoteHelp)}"></label>` : ''}
				<div class="db-head-actions" style="margin-top:10px">
					<button type="button" class="db-btn db-btn--ghost db-btn--sm" data-reset-terms>${esc(t.resetTerms)}</button>
					<button type="button" class="db-btn" data-save-company>${esc(t.save)}</button>
				</div>
			</div>`;

		const getLogo = bindLogoPicker(container, co.logo_id);
		const getStamp = has('contracts') ? bindLogoPicker(container, co.stamp_id, 'stamp') : () => co.stamp_id || 0;

		container.querySelector('[data-reset-terms]').addEventListener('click', () => {
			container.querySelector('[data-terms]').value = s.default_terms;
		});

		container.querySelector('[data-save-company]').addEventListener('click', async () => {
			const company = {};
			container.querySelectorAll('[data-co]').forEach((el) => { company[el.dataset.co] = el.value.trim(); });
			company.logo_id = getLogo();
			company.stamp_id = getStamp();
			try {
				await api.post('settings/company', {
					company,
					contract_prefix: container.querySelector('[data-prefix]').value.trim(),
					contract_terms: container.querySelector('[data-terms]').value,
					contract_terms_en: container.querySelector('[data-terms-en]').value,
					contract_terms_fr: container.querySelector('[data-terms-fr]').value,
					...(has('contracts') ? {
						extension_signature: container.querySelector('[data-ext-signature]').checked,
						extension_note: container.querySelector('[data-ext-note]').value.trim(),
					} : {}),
				});
				toast(t.saved);
			} catch (err) {
				toast(err.message, true);
			}
		});
	}

	/* ---------- Taxes panel (Settings) ---------- */

	async function renderTaxesPanel(container) {
		const taxes = await api.get('taxes');
		let editingId = 0;

		const rows = taxes.map((x) => `
			<tr data-id="${x.id}">
				<td><strong>${esc(x.name)}</strong></td>
				<td>${x.rate.toFixed(2)}%</td>
				<td>${x.is_default ? `<span class="db-badge">${esc(t.defaultLabel)}</span>` : ''}</td>
				<td class="db-row-actions">
					<button class="db-btn db-btn--ghost db-btn--sm" data-edit>${esc(t.edit)}</button>
					<button class="db-btn db-btn--danger db-btn--sm" data-delete>${esc(t.delete)}</button>
				</td>
			</tr>`).join('');

		container.innerHTML = `
			<div class="db-panel">
				<div class="db-panel--pad" style="padding-bottom:0"><h3>${esc(t.taxRates)}</h3></div>
				${taxes.length ? `
				<table class="db-table">
					<thead><tr><th>${esc(t.name)}</th><th>${esc(t.rate)}</th><th></th><th></th></tr></thead>
					<tbody>${rows}</tbody>
				</table>` : ''}
				<form id="db-tax-form" class="db-loc-form">
					<input type="text" name="name" placeholder="${esc(t.name)} *" required>
					<input type="number" name="rate" placeholder="${esc(t.rate)}" min="0" step="0.01" style="width:120px">
					<label class="db-check"><input type="checkbox" name="is_default"> ${esc(t.defaultLabel)}</label>
					<button type="submit" class="db-btn db-btn--sm">${esc(t.add)}</button>
				</form>
			</div>`;

		const form = container.querySelector('#db-tax-form');
		const submitBtn = form.querySelector('button[type="submit"]');

		form.addEventListener('submit', async (e) => {
			e.preventDefault();
			const payload = {
				name: form.elements.name.value.trim(),
				rate: parseFloat(form.elements.rate.value) || 0,
				is_default: form.elements.is_default.checked,
			};
			try {
				if (editingId) {
					await api.put('taxes/' + editingId, payload);
				} else {
					await api.post('taxes', payload);
				}
				toast(t.saved);
				renderTaxesPanel(container);
			} catch (err) {
				toast(err.message, true);
			}
		});

		container.querySelectorAll('tr[data-id]').forEach((tr) => {
			const tax = taxes.find((x) => x.id === parseInt(tr.dataset.id, 10));
			tr.querySelector('[data-edit]').addEventListener('click', () => {
				editingId = tax.id;
				form.elements.name.value = tax.name;
				form.elements.rate.value = tax.rate;
				form.elements.is_default.checked = tax.is_default;
				submitBtn.textContent = t.save;
				form.elements.name.focus();
			});
			tr.querySelector('[data-delete]').addEventListener('click', async () => {
				if (!window.confirm(t.confirmDeleteTax)) {
					return;
				}
				try {
					await api.del('taxes/' + tax.id);
					renderTaxesPanel(container);
				} catch (err) {
					toast(err.message, true);
				}
			});
		});
	}

	/* ---------- Restrictions panel (Settings) ---------- */

	async function renderRestrictionsPanel(container, vehicles) {
		const restrictions = await api.get('restrictions');
		let editingId = 0;

		const vehicleName = (id) => {
			const v = vehicles.find((x) => x.id === id);
			return v ? v.name : t.allVehicles;
		};

		const rows = restrictions.map((r) => `
			<tr data-id="${r.id}">
				<td><strong>${esc(r.name)}</strong></td>
				<td>${esc(r.date_from)} → ${esc(r.date_to)}</td>
				<td>${r.min_days || '—'} / ${r.max_days || '—'}</td>
				<td class="db-muted">${esc(r.vehicle_id ? vehicleName(r.vehicle_id) : t.allVehicles)}</td>
				<td class="db-row-actions">
					<button class="db-btn db-btn--ghost db-btn--sm" data-edit>${esc(t.edit)}</button>
					<button class="db-btn db-btn--danger db-btn--sm" data-delete>${esc(t.delete)}</button>
				</td>
			</tr>`).join('');

		const vehicleOpts = [`<option value="0">${esc(t.allVehicles)}</option>`]
			.concat(vehicles.map((v) => `<option value="${v.id}">${esc(v.name)}</option>`))
			.join('');

		container.innerHTML = `
			<div class="db-panel">
				<div class="db-panel--pad" style="padding-bottom:0">
					<h3>${esc(t.restrictions)}</h3>
					<p class="db-muted" style="margin:4px 0 12px">${esc(t.restrictionsHelp)}</p>
				</div>
				${restrictions.length ? `
				<table class="db-table">
					<thead><tr><th>${esc(t.name)}</th><th>${esc(t.from)} → ${esc(t.to)}</th><th>${esc(t.minDays)} / ${esc(t.maxDays)}</th><th>${esc(t.vehicle)}</th><th></th></tr></thead>
					<tbody>${rows}</tbody>
				</table>` : ''}
				<form id="db-restriction-form" class="db-loc-form">
					<input type="text" name="name" placeholder="${esc(t.name)} *" required>
					<input type="date" name="date_from" required>
					<input type="date" name="date_to" required>
					<input type="number" name="min_days" placeholder="${esc(t.minDays)}" min="0" step="1" style="width:100px">
					<input type="number" name="max_days" placeholder="${esc(t.maxDays)}" min="0" step="1" style="width:100px">
					<select name="vehicle_id">${vehicleOpts}</select>
					<button type="submit" class="db-btn db-btn--sm">${esc(t.add)}</button>
				</form>
			</div>`;

		const form = container.querySelector('#db-restriction-form');
		const submitBtn = form.querySelector('button[type="submit"]');

		form.addEventListener('submit', async (e) => {
			e.preventDefault();
			const payload = {
				name: form.elements.name.value.trim(),
				date_from: form.elements.date_from.value,
				date_to: form.elements.date_to.value,
				min_days: parseInt(form.elements.min_days.value, 10) || 0,
				max_days: parseInt(form.elements.max_days.value, 10) || 0,
				vehicle_id: parseInt(form.elements.vehicle_id.value, 10) || 0,
			};
			try {
				if (editingId) {
					await api.put('restrictions/' + editingId, payload);
				} else {
					await api.post('restrictions', payload);
				}
				toast(t.saved);
				renderRestrictionsPanel(container, vehicles);
			} catch (err) {
				toast(err.message, true);
			}
		});

		container.querySelectorAll('tr[data-id]').forEach((tr) => {
			const restriction = restrictions.find((r) => r.id === parseInt(tr.dataset.id, 10));
			tr.querySelector('[data-edit]').addEventListener('click', () => {
				editingId = restriction.id;
				form.elements.name.value = restriction.name;
				form.elements.date_from.value = restriction.date_from;
				form.elements.date_to.value = restriction.date_to;
				form.elements.min_days.value = restriction.min_days || '';
				form.elements.max_days.value = restriction.max_days || '';
				form.elements.vehicle_id.value = restriction.vehicle_id;
				submitBtn.textContent = t.save;
				form.elements.name.focus();
			});
			tr.querySelector('[data-delete]').addEventListener('click', async () => {
				if (!window.confirm(t.confirmDeleteRestriction)) {
					return;
				}
				try {
					await api.del('restrictions/' + restriction.id);
					renderRestrictionsPanel(container, vehicles);
				} catch (err) {
					toast(err.message, true);
				}
			});
		});
	}

	/* ---------- Seasons / Price types / Discounts panels (Settings) ---------- */

	async function renderSeasonsPanel(container) {
		const [seasons, vehicles] = await Promise.all([api.get('seasons'), api.get('vehicles')]);
		const vehicleName = (id) => (vehicles.find((v) => v.id === id) || { name: '#' + id }).name;
		let editingId = 0;

		container.innerHTML = `
			<div class="db-panel">
				<div class="db-panel--pad" style="padding-bottom:0">
					<h3>${esc(t.seasons)}</h3>
					<p class="db-muted" style="margin:4px 0 12px">${esc(t.seasonsHelp)}</p>
				</div>
				${seasons.length ? `
				<table class="db-table">
					<thead><tr><th>${esc(t.name)}</th><th>${esc(t.from)} → ${esc(t.to)}</th><th>${esc(t.adjustment)}</th><th>${esc(t.vehicles)}</th><th></th></tr></thead>
					<tbody>${seasons.map((x) => `
						<tr data-id="${x.id}">
							<td><strong>${esc(x.name)}</strong></td>
							<td>${esc(x.date_from)} → ${esc(x.date_to)}</td>
							<td>${x.adjustment > 0 ? '+' : ''}${x.adjustment.toFixed(2)}%</td>
							<td>${esc(x.vehicle_ids.length ? x.vehicle_ids.map(vehicleName).join(', ') : t.allVehicles)}</td>
							<td class="db-row-actions">
								<button class="db-btn db-btn--ghost db-btn--sm" data-edit>${esc(t.edit)}</button>
								<button class="db-btn db-btn--danger db-btn--sm" data-delete>${esc(t.delete)}</button>
							</td>
						</tr>`).join('')}</tbody>
				</table>` : ''}
				<form class="db-loc-form">
					<input type="text" name="name" placeholder="${esc(t.name)} *" required>
					<input type="date" name="date_from" required>
					<input type="date" name="date_to" required>
					<input type="number" name="adjustment" placeholder="${esc(t.adjustment)}" step="0.01" style="width:130px">
					<button type="submit" class="db-btn db-btn--sm">${esc(t.add)}</button>
					<fieldset class="db-season-vehicles" style="flex-basis:100%;border:0;padding:0;margin:0">
						<legend class="db-muted" style="padding:0;margin-bottom:4px">${esc(t.seasonVehicles)}</legend>
						${vehicles.map((v) => `<label class="db-check"><input type="checkbox" name="vehicle_ids" value="${v.id}"> ${esc(v.name)}</label>`).join(' ')}
					</fieldset>
				</form>
			</div>`;

		const form = container.querySelector('form');
		const pickedVehicles = () => [...form.querySelectorAll('input[name="vehicle_ids"]:checked')].map((i) => parseInt(i.value, 10));
		const submitBtn = form.querySelector('button[type="submit"]');

		form.addEventListener('submit', async (e) => {
			e.preventDefault();
			const payload = {
				name: form.elements.name.value.trim(),
				date_from: form.elements.date_from.value,
				date_to: form.elements.date_to.value,
				adjustment: parseFloat(form.elements.adjustment.value) || 0,
				vehicle_ids: pickedVehicles(),
			};
			try {
				if (editingId) {
					await api.put('seasons/' + editingId, payload);
				} else {
					await api.post('seasons', payload);
				}
				toast(t.saved);
				renderSeasonsPanel(container);
			} catch (err) {
				toast(err.message, true);
			}
		});

		container.querySelectorAll('tr[data-id]').forEach((tr) => {
			const season = seasons.find((x) => x.id === parseInt(tr.dataset.id, 10));
			tr.querySelector('[data-edit]').addEventListener('click', () => {
				editingId = season.id;
				form.elements.name.value = season.name;
				form.elements.date_from.value = season.date_from;
				form.elements.date_to.value = season.date_to;
				form.elements.adjustment.value = season.adjustment;
				form.querySelectorAll('input[name="vehicle_ids"]').forEach((i) => { i.checked = season.vehicle_ids.includes(parseInt(i.value, 10)); });
				submitBtn.textContent = t.save;
				form.elements.name.focus();
			});
			tr.querySelector('[data-delete]').addEventListener('click', async () => {
				if (!window.confirm(t.confirmDeleteSeason)) {
					return;
				}
				try {
					await api.del('seasons/' + season.id);
					renderSeasonsPanel(container);
				} catch (err) {
					toast(err.message, true);
				}
			});
		});
	}

	async function renderPriceTypesPanel(container) {
		const priceTypes = await api.get('price-types');
		let editingId = 0;

		container.innerHTML = `
			<div class="db-panel">
				<div class="db-panel--pad" style="padding-bottom:0">
					<h3>${esc(t.priceTypes)}</h3>
					<p class="db-muted" style="margin:4px 0 12px">${esc(t.priceTypesHelp)}</p>
				</div>
				${priceTypes.length ? `
				<table class="db-table">
					<thead><tr><th>${esc(t.name)}</th><th>${esc(t.amount)}</th><th></th><th></th></tr></thead>
					<tbody>${priceTypes.map((x) => `
						<tr data-id="${x.id}">
							<td><strong>${esc(x.name)}</strong></td>
							<td>${x.mode === 'per_day' ? x.amount.toFixed(2) + ' ' + esc(cur) + '/' + esc(t.day) : '+' + x.amount.toFixed(2) + '%'}</td>
							<td>${x.is_default ? `<span class="db-badge">${esc(t.defaultLabel)}</span>` : ''}</td>
							<td class="db-row-actions">
								<button class="db-btn db-btn--ghost db-btn--sm" data-edit>${esc(t.edit)}</button>
								<button class="db-btn db-btn--danger db-btn--sm" data-delete>${esc(t.delete)}</button>
							</td>
						</tr>`).join('')}</tbody>
				</table>` : ''}
				<form class="db-loc-form">
					<input type="text" name="name" placeholder="${esc(t.name)} *" required>
					<select name="mode">
						<option value="percent">${esc(t.percentOfRental)}</option>
						<option value="per_day">${esc(t.perDay)}</option>
					</select>
					<input type="number" name="amount" placeholder="${esc(t.amount)}" min="0" step="0.01" style="width:120px">
					<label class="db-check"><input type="checkbox" name="is_default"> ${esc(t.defaultLabel)}</label>
					<button type="submit" class="db-btn db-btn--sm">${esc(t.add)}</button>
				</form>
			</div>`;

		const form = container.querySelector('form');
		const submitBtn = form.querySelector('button[type="submit"]');

		form.addEventListener('submit', async (e) => {
			e.preventDefault();
			const payload = {
				name: form.elements.name.value.trim(),
				mode: form.elements.mode.value,
				amount: parseFloat(form.elements.amount.value) || 0,
				is_default: form.elements.is_default.checked,
			};
			try {
				if (editingId) {
					await api.put('price-types/' + editingId, payload);
				} else {
					await api.post('price-types', payload);
				}
				toast(t.saved);
				renderPriceTypesPanel(container);
			} catch (err) {
				toast(err.message, true);
			}
		});

		container.querySelectorAll('tr[data-id]').forEach((tr) => {
			const priceType = priceTypes.find((x) => x.id === parseInt(tr.dataset.id, 10));
			tr.querySelector('[data-edit]').addEventListener('click', () => {
				editingId = priceType.id;
				form.elements.name.value = priceType.name;
				form.elements.mode.value = priceType.mode;
				form.elements.amount.value = priceType.amount;
				form.elements.is_default.checked = priceType.is_default;
				submitBtn.textContent = t.save;
				form.elements.name.focus();
			});
			tr.querySelector('[data-delete]').addEventListener('click', async () => {
				if (!window.confirm(t.confirmDeletePriceType)) {
					return;
				}
				try {
					await api.del('price-types/' + priceType.id);
					renderPriceTypesPanel(container);
				} catch (err) {
					toast(err.message, true);
				}
			});
		});
	}

	async function renderDiscountsPanel(container) {
		const discounts = await api.get('discounts');
		let editingId = 0;

		container.innerHTML = `
			<div class="db-panel">
				<div class="db-panel--pad" style="padding-bottom:0">
					<h3>${esc(t.discounts)}</h3>
					<p class="db-muted" style="margin:4px 0 12px">${esc(t.discountsHelp)}</p>
				</div>
				${discounts.length ? `
				<table class="db-table">
					<thead><tr><th>${esc(t.minDays)}</th><th>${esc(t.discountPercent)}</th><th></th></tr></thead>
					<tbody>${discounts.map((x) => `
						<tr data-id="${x.id}">
							<td><strong>${x.min_days}+</strong></td>
							<td>−${x.percent.toFixed(2)}%</td>
							<td class="db-row-actions">
								<button class="db-btn db-btn--ghost db-btn--sm" data-edit>${esc(t.edit)}</button>
								<button class="db-btn db-btn--danger db-btn--sm" data-delete>${esc(t.delete)}</button>
							</td>
						</tr>`).join('')}</tbody>
				</table>` : ''}
				<form class="db-loc-form">
					<input type="number" name="min_days" placeholder="${esc(t.minDays)} *" min="1" step="1" required style="width:120px">
					<input type="number" name="percent" placeholder="${esc(t.discountPercent)}" min="0" step="0.01" style="width:130px">
					<button type="submit" class="db-btn db-btn--sm">${esc(t.add)}</button>
				</form>
			</div>`;

		const form = container.querySelector('form');
		const submitBtn = form.querySelector('button[type="submit"]');

		form.addEventListener('submit', async (e) => {
			e.preventDefault();
			const payload = {
				min_days: parseInt(form.elements.min_days.value, 10) || 0,
				percent: parseFloat(form.elements.percent.value) || 0,
			};
			try {
				if (editingId) {
					await api.put('discounts/' + editingId, payload);
				} else {
					await api.post('discounts', payload);
				}
				toast(t.saved);
				renderDiscountsPanel(container);
			} catch (err) {
				toast(err.message, true);
			}
		});

		container.querySelectorAll('tr[data-id]').forEach((tr) => {
			const discount = discounts.find((x) => x.id === parseInt(tr.dataset.id, 10));
			tr.querySelector('[data-edit]').addEventListener('click', () => {
				editingId = discount.id;
				form.elements.min_days.value = discount.min_days;
				form.elements.percent.value = discount.percent;
				submitBtn.textContent = t.save;
				form.elements.min_days.focus();
			});
			tr.querySelector('[data-delete]').addEventListener('click', async () => {
				if (!window.confirm(t.confirmDeleteDiscount)) {
					return;
				}
				try {
					await api.del('discounts/' + discount.id);
					renderDiscountsPanel(container);
				} catch (err) {
					toast(err.message, true);
				}
			});
		});
	}

	/* ---------- Extras panel (Settings) ---------- */

	async function renderExtrasPanel(container) {
		const [extras, vehicles] = await Promise.all([api.get('extras'), api.get('vehicles')]);
		let editingId = 0;
		const vehicleName = (id) => (vehicles.find((v) => v.id === id) || {}).name || '#' + id;

		const rows = extras.map((x) => `
			<tr data-id="${x.id}">
				<td>${x.image ? `<img src="${esc(x.image)}" alt="" style="width:36px;height:36px;object-fit:cover;border-radius:6px;vertical-align:middle;margin-right:8px">` : ''}<strong>${esc(x.name)}</strong></td>
				<td>${x.price.toFixed(2)} ${esc(cur)}${x.price_type === 'per_day' ? '/' + esc(t.day) : ''}</td>
				<td class="db-muted">${esc(x.price_type === 'per_day' ? t.perDay : t.fixed)}${x.tax_rate !== null ? ` · ${esc(t.vat)} ${x.tax_rate}%` : ''}${x.max_price !== null ? ` · ${esc(t.extraMax)} ${x.max_price.toFixed(2)} ${esc(cur)}` : ''}${x.is_fee ? ` · <span class="db-badge">${esc(t.feeExtra)}</span>` : ''}${x.mandatory ? ` · <span class="db-badge">${esc(t.extraMandatory)}</span>` : ''}${x.multiple ? ` · ${esc(t.extraMultiple)}` : ''}${x.vehicles.length ? `<br>${esc(t.extraOnlyFor)}: ${esc(x.vehicles.map(vehicleName).join(', '))}` : ''}</td>
				<td class="db-row-actions">
					<button class="db-btn db-btn--ghost db-btn--sm" data-edit>${esc(t.edit)}</button>
					<button class="db-btn db-btn--danger db-btn--sm" data-delete>${esc(t.delete)}</button>
				</td>
			</tr>`).join('');

		container.innerHTML = `
			<div class="db-panel">
				<div class="db-panel--pad" style="padding-bottom:0">
					<h3>${esc(t.extras)}</h3>
				</div>
				${extras.length ? `
				<table class="db-table">
					<thead><tr><th>${esc(t.name)}</th><th>${esc(t.price)}</th><th></th><th></th></tr></thead>
					<tbody>${rows}</tbody>
				</table>` : ''}
				<form id="db-extra-form" class="db-loc-form">
					<input type="text" name="name" placeholder="${esc(t.name)} *" required>
					<input type="number" name="price" placeholder="${esc(t.price)}" min="0" step="0.01">
					<select name="price_type">
						<option value="per_day">${esc(t.perDay)}</option>
						<option value="fixed">${esc(t.fixed)}</option>
					</select>
					<input type="number" name="tax_rate" placeholder="${esc(t.extraVatPlaceholder)}" min="0" max="100" step="0.01" title="${esc(t.extraVatHelp)}" style="max-width:150px">
					<input type="number" name="max_price" placeholder="${esc(t.extraMax)}" min="0" step="0.01" title="${esc(t.extraMaxHelp)}" style="max-width:130px">
					<label class="db-check" title="${esc(t.feeExtraHelp)}"><input type="checkbox" name="is_fee"> ${esc(t.feeExtra)}</label>
					<label class="db-check" title="${esc(t.extraMandatoryHelp)}"><input type="checkbox" name="mandatory"> ${esc(t.extraMandatory)}</label>
					<label class="db-check" title="${esc(t.extraMultipleHelp)}"><input type="checkbox" name="multiple"> ${esc(t.extraMultiple)}</label>
					<span class="db-loc-wide" style="display:flex;align-items:center;gap:8px">
						<input type="hidden" name="image_id" value="">
						<img data-extra-img alt="" hidden style="width:44px;height:44px;object-fit:cover;border-radius:6px">
						<button type="button" class="db-btn db-btn--ghost db-btn--sm" data-extra-photo>${esc(t.choosePhoto)}</button>
						<button type="button" class="db-btn db-btn--danger db-btn--sm" data-extra-photo-remove hidden>${esc(t.removePhoto)}</button>
					</span>
					${vehicles.length ? `<div class="db-loc-wide"><small class="db-muted">${esc(t.extraVehiclesHelp)}</small>
						<div class="db-checks" style="margin-top:6px">${vehicles.map((v) => `<label class="db-check"><input type="checkbox" name="vehicles" value="${v.id}"> ${esc(v.name)}</label>`).join('')}</div></div>` : ''}
					<button type="submit" class="db-btn db-btn--sm">${esc(t.add)}</button>
				</form>
				<p class="db-muted" style="margin:0 16px 14px;font-size:12px">${esc(t.extraVatHelp)} ${esc(t.feeExtraHelp)}</p>
			</div>`;

		const form = container.querySelector('#db-extra-form');
		const submitBtn = form.querySelector('button[type="submit"]');
		// Photo of the extra (WordPress media library), shown to customers next to it
		const extraImg = form.querySelector('[data-extra-img]');
		const extraRemove = form.querySelector('[data-extra-photo-remove]');
		const setExtraPhoto = (id, url) => {
			form.elements.image_id.value = id;
			extraImg.src = url || '';
			extraImg.hidden = !url;
			extraRemove.hidden = !url;
		};
		let extraFrame = null;
		form.querySelector('[data-extra-photo]').addEventListener('click', () => {
			if (!window.wp || !window.wp.media) {
				return;
			}
			if (!extraFrame) {
				extraFrame = window.wp.media({ title: t.choosePhoto, multiple: false, library: { type: 'image' } });
				extraFrame.on('select', () => {
					const att = extraFrame.state().get('selection').first().toJSON();
					setExtraPhoto(att.id, (att.sizes && att.sizes.thumbnail && att.sizes.thumbnail.url) || att.url);
				});
			}
			extraFrame.open();
		});
		extraRemove.addEventListener('click', () => setExtraPhoto('', ''));

		form.addEventListener('submit', async (e) => {
			e.preventDefault();
			const payload = {
				name: form.elements.name.value.trim(),
				price: parseFloat(form.elements.price.value) || 0,
				price_type: form.elements.price_type.value,
				tax_rate: form.elements.tax_rate.value === '' ? '' : parseFloat(form.elements.tax_rate.value),
				is_fee: form.elements.is_fee.checked,
				max_price: form.elements.max_price.value === '' ? '' : parseFloat(form.elements.max_price.value),
				mandatory: form.elements.mandatory.checked,
				multiple: form.elements.multiple.checked,
				image_id: form.elements.image_id.value === '' ? 0 : parseInt(form.elements.image_id.value, 10),
				vehicles: [...form.querySelectorAll('input[name="vehicles"]:checked')].map((i) => parseInt(i.value, 10)),
			};
			try {
				if (editingId) {
					await api.put('extras/' + editingId, payload);
				} else {
					await api.post('extras', payload);
				}
				toast(t.saved);
				renderExtrasPanel(container);
			} catch (err) {
				toast(err.message, true);
			}
		});

		container.querySelectorAll('tr[data-id]').forEach((tr) => {
			const extra = extras.find((x) => x.id === parseInt(tr.dataset.id, 10));
			tr.querySelector('[data-edit]').addEventListener('click', () => {
				editingId = extra.id;
				form.elements.name.value = extra.name;
				form.elements.price.value = extra.price || '';
				form.elements.price_type.value = extra.price_type;
				form.elements.tax_rate.value = extra.tax_rate !== null ? extra.tax_rate : '';
				form.elements.is_fee.checked = !!extra.is_fee;
				form.elements.max_price.value = extra.max_price !== null ? extra.max_price : '';
				form.elements.mandatory.checked = !!extra.mandatory;
				form.elements.multiple.checked = !!extra.multiple;
				setExtraPhoto(extra.image_id || '', extra.image || '');
				form.querySelectorAll('input[name="vehicles"]').forEach((cb) => {
					cb.checked = extra.vehicles.includes(parseInt(cb.value, 10));
				});
				submitBtn.textContent = t.save;
				form.elements.name.focus();
			});
			tr.querySelector('[data-delete]').addEventListener('click', async () => {
				if (!window.confirm(t.confirmDeleteExtra)) {
					return;
				}
				try {
					await api.del('extras/' + extra.id);
					renderExtrasPanel(container);
				} catch (err) {
					toast(err.message, true);
				}
			});
		});
	}

	/* ---------- Views ---------- */

	function comingSoon() {
		$view.innerHTML = `
			<div class="db-empty">
				<div class="db-empty-icon">🔧</div>
				<h3>${esc(t.comingSoon)}</h3>
				<p class="db-muted">${esc(t.comingSoonText)}</p>
			</div>`;
	}

	const views = {
		dashboard: {
			async render() {
				$view.innerHTML = `<div class="db-loading">${esc(t.loading)}</div>`;
				const [s, vehicles, ops, fin] = await Promise.all([
					api.get('stats'),
					api.get('vehicles'),
					has('operations') ? api.get('operations') : Promise.resolve(null),
					can('drivebook_finance') && has('reports') ? api.get('reports') : Promise.resolve(null),
				]);
				const off = vehicles.filter((v) => v.meta.vehicle_status && v.meta.vehicle_status !== 'available');
				const flagged = vehicles.filter((v) => (v.alerts || []).length || off.includes(v));

				const attention = flagged.length
					? `<ul class="db-attention">${flagged.map((v) => `
						<li data-vehicle="${v.id}">
							<strong>${esc(v.name)}</strong>${v.meta.plate ? ` <span class="db-plate">${esc(v.meta.plate)}</span>` : ''}
							${off.includes(v) ? vehicleStatusBadge(v.meta.vehicle_status) : ''}
							${(v.alerts || []).map((a) => `<span class="db-alert-row db-alert-row--${esc(a.level)}">⚠ ${esc(alertText(a))}</span>`).join('')}
						</li>`).join('')}</ul>`
					: `<p class="db-muted" style="margin:0">✓ ${esc(t.noAlerts)}</p>`;

				const setup = can('drivebook_settings') ? await api.get('setup').catch(() => null) : null;
				// A brand-new install opens the setup assistant once per browser session.
				if (setup && !setup.done && setup.vehicles === 0 && !window.sessionStorage.getItem('drivebookSetupShown')) {
					window.sessionStorage.setItem('drivebookSetupShown', '1');
					window.location.hash = '#/setup';
					return;
				}
				const setupDone = setup ? Object.values(setup.steps).filter(Boolean).length : 0;
				const setupBanner = setup && !setup.done ? `
					<div class="db-setup-banner">
						<div><strong>${esc(t.setupTitle)}</strong><br><span class="db-muted">${esc(t.setupProgress.replace('%1$d', setupDone).replace('%2$d', Object.keys(setup.steps).length))}</span></div>
						<a class="db-btn db-btn--sm" href="#/setup">${esc(t.setupContinue)}</a>
					</div>` : '';
				const demoBanner = setup && setup.demo ? `
					<div class="db-setup-banner db-setup-banner--demo">
						<div><strong>${esc(t.demoLoaded)}</strong><br><span class="db-muted">${esc(t.demoLoadedHelp)}</span></div>
						<span class="db-inline-actions" style="margin:0"><button type="button" class="db-btn db-btn--sm" data-refresh-demo>${esc(t.refreshDemo)}</button><button type="button" class="db-btn db-btn--ghost db-btn--sm" data-remove-demo>${esc(t.removeDemo)}</button></span>
					</div>` : '';

				let proCardHidden = false;
				try { proCardHidden = localStorage.getItem('dbProCardHidden') === '1'; } catch (e) { /* storage off */ }
				const proCard = !cfg.pro && !proCardHidden ? `
					<div class="db-setup-banner" data-pro-card>
						<div><strong>${esc(t.proCardTitle)}</strong><br><span class="db-muted">${esc(t.proCardText)}</span></div>
						<span class="db-inline-actions" style="margin:0"><a class="db-btn db-btn--sm" href="${esc(cfg.proUrls.dashboard)}" target="_blank" rel="noopener">${esc(t.proLearnMore)}</a><button type="button" class="db-btn db-btn--ghost db-btn--sm" data-pro-hide>${esc(t.proCardHide)}</button></span>
					</div>` : '';
				$view.innerHTML = `${setupBanner}${demoBanner}${proCard}
					<div class="db-cards">
						<a class="db-card" href="#/fleet"><span class="db-card-value">${s.vehicles}</span><span class="db-card-label">${esc(t.statVehicles)}</span></a>
						<a class="db-card" href="#/fleet"><span class="db-card-value">${vehicles.length - off.length}</span><span class="db-card-label">${esc(t.statAvailableVehicles)}</span></a>
						<a class="db-card" href="#/bookings"><span class="db-card-value">${s.bookings}</span><span class="db-card-label">${esc(t.statBookings)}</span></a>
						<div class="db-card"><span class="db-card-value">${flagged.length}</span><span class="db-card-label">${esc(t.alertsTitle)}</span></div>
					</div>
					${ops ? `
					<div class="db-cards">
						<a class="db-card" href="#/operations"><span class="db-card-value">${ops.counts.pickups_done}/${ops.counts.pickups}</span><span class="db-card-label">${esc(t.deliveriesToday)}</span></a>
						<a class="db-card" href="#/operations"><span class="db-card-value">${ops.counts.returns_done}/${ops.counts.returns}</span><span class="db-card-label">${esc(t.collectionsToday)}</span></a>
						<a class="db-card${ops.counts.overdue ? ' db-card--alert' : ''}" href="#/operations"><span class="db-card-value">${ops.counts.overdue}</span><span class="db-card-label">${esc(t.overdue)}</span></a>
						<a class="db-card" href="#/operations"><span class="db-card-value">${ops.counts.fleet_occupied}</span><span class="db-card-label">${esc(t.fleet_occupied)}</span></a>
					</div>` : ''}
					${fin ? `
					<div class="db-cards">
						<a class="db-card" href="#/reports"><span class="db-card-value">${money(fin.summary.net_revenue)}</span><span class="db-card-label">${esc(t.revenueThisMonth)}</span></a>
						<a class="db-card" href="#/reports"><span class="db-card-value">${signed(fin.summary.profit)}</span><span class="db-card-label">${esc(t.profitThisMonth)}</span></a>
						<a class="db-card" href="#/reports"><span class="db-card-value">${pct(fin.summary.occupancy)}</span><span class="db-card-label">${esc(t.occupancyThisMonth)}</span></a>
						<a class="db-card" href="#/reports"><span class="db-card-value">${money(fin.summary.adr)}</span><span class="db-card-label">${esc(t.adr)}</span></a>
					</div>` : ''}
					<div class="db-panel db-panel--pad">
						<h3>${esc(t.alertsTitle)}</h3>
						${attention}
					</div>`;

				const proHide = $view.querySelector('[data-pro-hide]');
				if (proHide) proHide.addEventListener('click', () => { try { localStorage.setItem('dbProCardHidden', '1'); } catch (e) { /* storage off */ } $view.querySelector('[data-pro-card]').remove(); });
				const removeDemo = $view.querySelector('[data-remove-demo]');
				if (removeDemo) {
					removeDemo.addEventListener('click', () => removeDemoData(() => views.dashboard.render()));
				}
				const refreshDemo = $view.querySelector('[data-refresh-demo]');
				if (refreshDemo) {
					refreshDemo.addEventListener('click', () => refreshDemoData(() => views.dashboard.render()));
				}

				$view.querySelectorAll('.db-attention li').forEach((li) => {
					li.addEventListener('click', () => vehicleDetailModal(parseInt(li.dataset.vehicle, 10), () => views.dashboard.render()));
				});
			},
		},

		fleet: {
			async render() {
				$view.innerHTML = `<div class="db-loading">${esc(t.loading)}</div>`;

				const [vehicles, categories] = await Promise.all([
					api.get('vehicles'),
					api.get('vehicle-categories'),
				]);

				if (can('drivebook_fleet')) {
					$actions.innerHTML = `<button class="db-btn" id="db-add-vehicle">+ ${esc(t.newVehicle)}</button>`;
					$actions.querySelector('#db-add-vehicle').addEventListener('click', () => {
						vehicleModal(null, categories, () => views.fleet.render());
					});
				}

				if (!vehicles.length) {
					$view.innerHTML = `
						<div class="db-empty">
							<div class="db-empty-icon">🚗</div>
							<h3>${esc(t.emptyFleet)}</h3>
							<p class="db-muted">${esc(t.emptyFleetText)}</p>
						</div>`;
					return;
				}

				const rows = vehicles.map((v) => `
					<tr data-id="${v.id}">
						<td class="db-cell-vehicle">
							${v.thumbnail ? `<img class="db-thumb" src="${esc(v.thumbnail)}" alt="">` : '<span class="db-thumb db-thumb--empty">🚗</span>'}
							<span><strong>${esc(v.name)}</strong><br><span class="db-muted">${esc([v.meta.brand, v.meta.model].filter(Boolean).join(' '))}</span></span>
						</td>
						<td>${v.meta.plate ? `<span class="db-plate">${esc(v.meta.plate)}</span>` : '—'}</td>
						<td>${vehicleStatusBadge(v.meta.vehicle_status)}${alertIcons(v.alerts)}</td>
						<td>${v.categories.map((c) => `<span class="db-badge">${esc(c.name)}</span>`).join(' ') || '—'}</td>
						<td>${v.meta.transmission ? esc(label(v.meta.transmission)) : '—'}</td>
						<td>${v.meta.fuel ? esc(label(v.meta.fuel)) : '—'}</td>
						<td class="db-num">${v.meta.daily_rate ? esc(v.meta.daily_rate) + ' ' + esc(cur) : '—'}</td>
						<td class="db-row-actions"><button class="db-btn db-btn--ghost db-btn--sm" data-details>${esc(t.details)}</button>${can('drivebook_fleet') ? `
							<button class="db-btn db-btn--ghost db-btn--sm" data-edit>${esc(t.edit)}</button>
							<button class="db-btn db-btn--danger db-btn--sm" data-delete>${esc(t.delete)}</button>` : ''}
						</td>
					</tr>`).join('');

				$view.innerHTML = `
					<div class="db-panel">
						<table class="db-table">
							<thead><tr>
								<th>${esc(t.vehicleName)}</th><th>${esc(t.plate)}</th><th>${esc(t.vehicle_status)}</th><th>${esc(t.categories)}</th>
								<th>${esc(t.transmission)}</th><th>${esc(t.fuel)}</th><th>${esc(t.daily_rate)}</th><th></th>
							</tr></thead>
							<tbody>${rows}</tbody>
						</table>
					</div>`;

				$view.querySelectorAll('tr[data-id]').forEach((tr) => {
					const vehicle = vehicles.find((v) => v.id === parseInt(tr.dataset.id, 10));
					tr.querySelector('[data-details]').addEventListener('click', () => {
						vehicleDetailModal(vehicle.id, () => views.fleet.render());
					});
					if (!can('drivebook_fleet')) {
						return;
					}
					tr.querySelector('[data-edit]').addEventListener('click', () => {
						vehicleModal(vehicle, categories, () => views.fleet.render());
					});
					tr.querySelector('[data-delete]').addEventListener('click', async () => {
						if (!window.confirm(t.confirmDelete)) {
							return;
						}
						try {
							await api.del('vehicles/' + vehicle.id);
							toast(t.deleted);
							views.fleet.render();
						} catch (err) {
							toast(err.message, true);
						}
					});
				});
			},
		},

		bookings: {
			filter: { q: '', pickup: '', ret: '', vehicle: '', status: '' },
			sort: { key: '', dir: 1 },

			async render() {
				$view.innerHTML = `<div class="db-loading">${esc(t.loading)}</div>`;

				const [bookings, vehicles, locations, extras, priceTypes] = await Promise.all([
					api.get('bookings'),
					api.get('vehicles'),
					api.get('locations'),
					api.get('extras'),
					api.get('price-types'),
				]);

				if (can('drivebook_bookings')) {
					$actions.innerHTML = `<button class="db-btn" id="db-add-booking">+ ${esc(t.newBooking)}</button>`;
					$actions.querySelector('#db-add-booking').addEventListener('click', () => {
						bookingModal(null, vehicles, locations, extras, priceTypes, () => views.bookings.render());
					});
				}

				if (!bookings.length) {
					$view.innerHTML = `
						<div class="db-empty">
							<div class="db-empty-icon">📅</div>
							<h3>${esc(t.emptyBookings)}</h3>
							<p class="db-muted">${esc(t.emptyBookingsText)}</p>
						</div>`;
					return;
				}

				const fuelNote = (bk) => (bk.fuel_charge ? `<br><span class="db-paid-note is-due">⛽ ${esc(t.missingFuel)} ${bk.fuel_charge.eighths}/8: ${bk.fuel_charge.amount.toFixed(2)} ${esc(cur)}</span>` : '');
				const paidNote = (bk) => {
					const full = bk.paid + 0.004 >= bk.total;
					if (full) {
						return `<br><span class="db-paid-note is-full">${esc(t.fullyPaid)}</span>`;
					}
					return `<br><span class="db-paid-note">${esc(t.paidAmount)}: ${bk.paid.toFixed(2)} ${esc(cur)}</span>`
						+ `<br><span class="db-paid-note is-due">${esc(t.amountDue)}: ${(bk.total - bk.paid).toFixed(2)} ${esc(cur)}</span>`;
				};

				const rows = bookings.map((bk) => `
					<tr data-id="${bk.id}">
						<td class="db-muted">#${bk.id}${bk.created ? `<br><small>${fmtDate(bk.created).slice(0, 10)}</small>` : ''}</td>
						<td><strong>${esc(bk.customer.name)}</strong>${bk.customer.email ? `<br><span class="db-muted">${esc(bk.customer.email)}</span>` : ''}</td>
						<td>${esc(bk.vehicle_name || '—')}</td>
						<td>${fmtDate(bk.pickup)}</td>
						<td>${fmtDate(bk.return)}</td>
						<td class="db-num">${bk.total ? bk.total.toFixed(2) + ' ' + esc(cur) : '—'}${has('payments') && bk.total ? paidNote(bk) : ''}${fuelNote(bk)}</td>
						<td><span class="db-status db-status--${esc(bk.status)}">${esc(label(bk.status))}</span></td>
						<td class="db-row-actions">${can('drivebook_bookings') ? `
							<button class="db-btn db-btn--ghost db-btn--sm" data-edit>${esc(t.edit)}</button>
							<button class="db-btn db-btn--danger db-btn--sm" data-delete>${esc(t.delete)}</button>` : ''}
						</td>
					</tr>`).join('');

				const f = this.filter;
				const usedVehicles = vehicles.filter((v) => bookings.some((bk) => bk.vehicle_id === v.id));
				$view.innerHTML = `
					<div class="db-filters" id="db-booking-filters">
						<input type="search" class="db-search" data-f="q" placeholder="${esc(t.searchBookings)}" value="${esc(f.q)}">
						<label class="db-filter-date">${esc(t.pickup)} <input type="date" data-f="pickup" value="${esc(f.pickup)}"></label>
						<label class="db-filter-date">${esc(t.return)} <input type="date" data-f="ret" value="${esc(f.ret)}"></label>
						<select data-f="vehicle">
							<option value="">${esc(t.allVehicles)}</option>
							${usedVehicles.map((v) => `<option value="${v.id}"${String(v.id) === f.vehicle ? ' selected' : ''}>${esc(v.name)}</option>`).join('')}
						</select>
						<select data-f="status">
							<option value="">${esc(t.allStatuses)}</option>
							${STATUSES.map((st) => `<option value="${st}"${st === f.status ? ' selected' : ''}>${esc(label(st))}</option>`).join('')}
						</select>
					</div>
					<div class="db-panel">
						<table class="db-table">
							<thead><tr>
								${[['id', '#'], ['customer', t.customer], ['vehicle', t.vehicle], ['pickup', t.pickup], ['return', t.return], ['total', t.total], ['status', t.status]]
									.map(([k, name]) => `<th><button type="button" class="db-sort" data-sort="${k}" title="${esc(t.sortBy)}">${esc(name)} <span aria-hidden="true"></span></button></th>`).join('')}<th></th>
							</tr></thead>
							<tbody>${rows}</tbody>
						</table>
						<p class="db-muted db-filter-empty" hidden>${esc(t.noBookingsMatch)}</p>
					</div>`;

				// Filters run on the loaded list; they are kept while the page stays open.
				const applyFilters = () => {
					const q = f.q.toLowerCase().replace(/^#/, '');
					let shown = 0;
					$view.querySelectorAll('tr[data-id]').forEach((tr) => {
						const bk = bookings.find((b) => b.id === parseInt(tr.dataset.id, 10));
						const text = [bk.customer.name, bk.customer.email, bk.vehicle_name].join(' ').toLowerCase();
						const ok = (!q || String(bk.id) === q || text.includes(q))
							&& (!f.pickup || String(bk.pickup).startsWith(f.pickup))
							&& (!f.ret || String(bk.return).startsWith(f.ret))
							&& (!f.vehicle || String(bk.vehicle_id) === f.vehicle)
							&& (!f.status || bk.status === f.status);
						tr.hidden = !ok;
						shown += ok ? 1 : 0;
					});
					$view.querySelector('.db-filter-empty').hidden = shown > 0;
				};
				$view.querySelectorAll('#db-booking-filters [data-f]').forEach((el) => {
					el.addEventListener(el.tagName === 'SELECT' ? 'change' : 'input', () => {
						f[el.dataset.f] = el.value.trim();
						applyFilters();
					});
				});
				applyFilters();

				// Click a column title to sort by it; a second click reverses the order (like Excel).
				const sortValue = {
					id: (b) => b.id,
					customer: (b) => (b.customer.name || '').toLowerCase(),
					vehicle: (b) => (b.vehicle_name || '').toLowerCase(),
					pickup: (b) => String(b.pickup),
					return: (b) => String(b.return),
					total: (b) => b.total || 0,
					status: (b) => label(b.status),
				};
				const applySort = () => {
					const s = this.sort;
					$view.querySelectorAll('[data-sort]').forEach((btn) => {
						btn.querySelector('span').textContent = btn.dataset.sort === s.key ? (s.dir > 0 ? '▲' : '▼') : '';
						btn.closest('th').setAttribute('aria-sort', btn.dataset.sort === s.key ? (s.dir > 0 ? 'ascending' : 'descending') : 'none');
					});
					if (!s.key) {
						return;
					}
					const get = sortValue[s.key];
					const tbody = $view.querySelector('tbody');
					[...tbody.querySelectorAll('tr[data-id]')]
						.map((tr) => [tr, get(bookings.find((b) => b.id === parseInt(tr.dataset.id, 10)))])
						.sort(([, a], [, b]) => (typeof a === 'number' ? a - b : String(a).localeCompare(String(b), LOCALE)) * s.dir)
						.forEach(([tr]) => tbody.appendChild(tr));
				};
				$view.querySelectorAll('[data-sort]').forEach((btn) => btn.addEventListener('click', () => {
					const s = this.sort;
					s.dir = s.key === btn.dataset.sort ? -s.dir : (['id', 'pickup', 'return', 'total'].includes(btn.dataset.sort) ? -1 : 1);
					s.key = btn.dataset.sort;
					applySort();
				}));
				applySort();

				$view.querySelectorAll('tr[data-id]').forEach((tr) => {
					const booking = bookings.find((bk) => bk.id === parseInt(tr.dataset.id, 10));
					if (!can('drivebook_bookings')) {
						return;
					}
					tr.querySelector('[data-edit]').addEventListener('click', () => {
						bookingModal(booking, vehicles, locations, extras, priceTypes, () => views.bookings.render());
					});
					// #/bookings/123 (e.g. from Operations) opens that booking straight away.
					if (String(booking.id) === window.location.hash.replace(/^#\//, '').split('/')[1]) {
						history.replaceState(null, '', '#/bookings');
						bookingModal(booking, vehicles, locations, extras, priceTypes, () => views.bookings.render());
					}
					tr.querySelector('[data-delete]').addEventListener('click', async () => {
						if (!window.confirm(t.confirmDeleteBooking)) {
							return;
						}
						try {
							await api.del('bookings/' + booking.id);
							toast(t.bookingDeleted);
							views.bookings.render();
						} catch (err) {
							toast(err.message, true);
						}
					});
				});
			},
		},
		customers: {
			search: '',

			async render() {
				const self = this;

				$actions.innerHTML = `<button class="db-btn" id="db-add-customer">+ ${esc(t.newCustomer)}</button>`;
				$actions.querySelector('#db-add-customer').addEventListener('click', () => {
					customerModal(0, () => self.render());
				});

				if (!$view.querySelector('#db-customer-search')) {
					$view.innerHTML = `
						<input type="search" id="db-customer-search" class="db-search" placeholder="${esc(t.searchCustomers)}" value="${esc(self.search)}">
						<div id="db-customer-list"><div class="db-loading">${esc(t.loading)}</div></div>`;

					let timer = 0;
					$view.querySelector('#db-customer-search').addEventListener('input', (e) => {
						clearTimeout(timer);
						timer = setTimeout(() => {
							self.search = e.target.value.trim();
							self.render();
						}, 250);
					});
				}

				const list = $view.querySelector('#db-customer-list');
				const customers = await api.get('customers' + (self.search ? '?search=' + encodeURIComponent(self.search) : ''));

				if (!customers.length) {
					list.innerHTML = `
						<div class="db-empty">
							<div class="db-empty-icon">👤</div>
							<h3>${esc(t.emptyCustomers)}</h3>
							<p class="db-muted">${esc(t.emptyCustomersText)}</p>
						</div>`;
					return;
				}

				list.innerHTML = `
					<div class="db-panel">
						<table class="db-table">
							<thead><tr>
								<th>${esc(t.name)}</th><th>${esc(t.phone)}</th><th>${esc(t.nif)}</th>
								<th>${esc(t.rentals)}</th><th>${esc(t.spent)}</th>
							</tr></thead>
							<tbody>${customers.map((c) => `
								<tr data-id="${c.id}" class="db-row-link">
									<td><strong>${esc(c.name)}</strong>${c.email ? `<br><span class="db-muted">${esc(c.email)}</span>` : ''}</td>
									<td>${esc(c.phone) || '—'}</td>
									<td>${esc(c.nif) || '—'}</td>
									<td>${c.bookings}</td>
									<td class="db-num">${c.spent.toFixed(2)} ${esc(cur)}</td>
								</tr>`).join('')}</tbody>
						</table>
					</div>`;

				list.querySelectorAll('tr[data-id]').forEach((tr) => {
					tr.addEventListener('click', () => {
						customerModal(parseInt(tr.dataset.id, 10), () => self.render());
					});
				});
			},
		},

		setup: {
			step: 0,

			async render() {
				const self = this;
				$view.innerHTML = `<div class="db-loading">${esc(t.loading)}</div>`;

				const [st, s, taxes, inv] = await Promise.all([
					api.get('setup'),
					api.get('settings'),
					api.get('taxes'),
					has('invoicing') ? api.get('invoicing/settings') : Promise.resolve(null),
				]);

				const steps = [
					['company', t.setupCompany],
					['tax', t.setupPricing],
					['booking_page', t.setupBookingPage],
					['invoicing', t.invoicing],
					['vehicle', t.setupFleet],
				].filter(([k]) => k !== 'invoicing' || has('invoicing'));
				self.step = Math.min(self.step, steps.length - 1);
				const [key] = steps[self.step];
				const co = s.company || {};
				const tax = taxes.find((x) => x.is_default) || taxes[0] || null;
				const input = (name, text, value, type = 'text') =>
					`<label class="db-field"><span>${esc(text)}</span><input type="${type}" data-w="${name}" value="${esc(value ?? '')}"></label>`;

				const bodies = {
					company: () => `
						<p class="db-muted">${esc(t.setupCompanyHelp)}</p>
						<div class="db-form-grid">
							${input('name', t.companyName + ' *', co.name)}
							${input('nif', t.nif, co.nif)}
							${input('address', t.address, co.address)}
							${input('phone', t.phone, co.phone)}
							${input('email', t.email, co.email, 'email')}
						</div>
						${logoPickerHtml(co)}`,
					tax: () => `
						<p class="db-muted">${esc(t.setupPricingHelp)}</p>
						<div class="db-form-grid">
							<label class="db-field"><span>${esc(t.currency)}</span><select data-w="currency">${Object.entries(s.currencies).map(([code, symbol]) => `<option value="${code}"${s.currency === code ? ' selected' : ''}>${code} (${symbol})</option>`).join('')}</select></label>
							<span></span>
							${input('tax_name', t.setupTaxName, tax ? tax.name : 'IVA')}
							${input('tax_rate', t.setupTaxRate, tax ? tax.rate : '', 'number')}
						</div>
						<label class="db-check" style="margin-top:10px"><input type="checkbox" data-w="prices_include_tax"${s.prices_include_tax ? ' checked' : ''}> ${esc(t.pricesIncludeTax)}</label>`,
					booking_page: () => `<p class="db-muted">${esc(t.setupBookingPageHelp)}</p>${bookingPageHtml(st)}`,
					invoicing: () => `
						<p class="db-muted">${esc(t.invoicingHelp)}</p>
						<div class="db-setup-options">
							${inv.providers.map((p) => `<label class="db-check"><input type="radio" name="db-w-provider" value="${p.id}"${inv.settings.provider === p.id ? ' checked' : ''}> ${esc(p.label)}</label>`).join('')}
							<label class="db-check"><input type="radio" name="db-w-provider" value=""${inv.settings.provider ? '' : ' checked'}> ${esc(t.setupInvoicingLater)}</label>
						</div>
						<small class="db-muted">${esc(t.setupInvoicingNote)}</small>`,
					vehicle: () => `
						<p class="db-muted">${esc(t.setupFleetHelp)}</p>
						<p>${st.vehicles ? `✓ ${esc(t.setupFleetCount.replace('%d', st.vehicles))}` : esc(t.setupFleetEmpty)}</p>
						<div class="db-inline-actions">
							<button type="button" class="db-btn db-btn--sm" data-first-vehicle>+ ${esc(t.setupAddVehicle)}</button>
							${st.demo
								? `<button type="button" class="db-btn db-btn--ghost db-btn--sm" data-remove-demo>${esc(t.removeDemo)}</button>`
								: `<button type="button" class="db-btn db-btn--ghost db-btn--sm" data-load-demo>${esc(t.loadDemo)}</button>`}
						</div>
						<small class="db-muted">${esc(t.loadDemoHelp)}</small>`,
				};

				$view.innerHTML = `
					<div class="db-setup">
						<ol class="db-setup-steps">${steps.map(([k, text], i) => `
							<li class="${i === self.step ? 'is-current' : ''}${st.steps[k] ? ' is-done' : ''}" data-step="${i}"><span>${st.steps[k] ? '✓' : i + 1}</span>${esc(text)}</li>`).join('')}</ol>
						<div class="db-panel db-panel--pad db-setup-body">
							<h3>${esc(steps[self.step][1])}</h3>
							<div data-step-body>${bodies[key]()}</div>
							<div class="db-modal-actions">
								<button type="button" class="db-btn db-btn--ghost" data-skip-all style="margin-right:auto">${esc(t.setupFinishLater)}</button>
								${self.step > 0 ? `<button type="button" class="db-btn db-btn--ghost" data-prev>${esc(t.back)}</button>` : ''}
								<button type="button" class="db-btn" data-next>${esc(self.step === steps.length - 1 ? t.setupFinish : t.setupSaveNext)}</button>
							</div>
						</div>
					</div>`;

				const body = $view.querySelector('[data-step-body]');
				const w = (n) => body.querySelector(`[data-w="${n}"]`);
				const go = (i) => { self.step = Math.max(0, Math.min(steps.length - 1, i)); self.render(); };
				const getLogo = key === 'company' ? bindLogoPicker(body, co.logo_id) : null;

				if (key === 'booking_page') {
					bindBookingPage(body, () => self.render());
				}
				if (key === 'vehicle') {
					body.querySelector('[data-first-vehicle]').addEventListener('click', async () => {
						await api.post('setup/done', { done: true });
						window.location.hash = '#/fleet';
					});
					const load = body.querySelector('[data-load-demo]');
					if (load) {
						load.addEventListener('click', async () => {
							load.disabled = true;
							load.textContent = t.loading;
							try {
								await api.post('setup/demo');
								toast(t.demoLoadedToast);
							} catch (err) {
								toast(err.message, true);
							}
							self.render();
						});
					}
					const rem = body.querySelector('[data-remove-demo]');
					if (rem) {
						rem.addEventListener('click', () => removeDemoData(() => self.render()));
					}
				}

				async function saveStep() {
					if (key === 'company') {
						if (!w('name').value.trim()) {
							throw new Error(t.setupNameRequired);
						}
						await api.post('settings/company', {
							company: { name: w('name').value.trim(), nif: w('nif').value.trim(), address: w('address').value.trim(), phone: w('phone').value.trim(), email: w('email').value.trim(), logo_id: getLogo() },
							contract_prefix: s.contract_prefix,
							contract_terms: s.contract_terms,
						});
					}
					if (key === 'tax') {
						await api.post('settings', {
							currency: w('currency').value,
							notify_email: s.notify_email,
							remove_data: s.remove_data,
							prices_include_tax: w('prices_include_tax').checked,
							wash_after_return: s.wash_after_return,
						});
						const rate = parseFloat(w('tax_rate').value);
						const name = w('tax_name').value.trim();
						if (name && !Number.isNaN(rate)) {
							const payload = { name, rate, is_default: true };
							if (tax) {
								await api.put('taxes/' + tax.id, payload);
							} else {
								await api.post('taxes', payload);
							}
						}
					}
					if (key === 'booking_page') {
						// "Save and next" applies the choice too, not only the "Use this page" button.
						const chosen = parseInt(body.querySelector('[data-page]').value, 10) || 0;
						if (!st.booking_page || st.booking_page.id !== chosen) {
							await api.post('setup/booking-page', { page_id: chosen });
						}
					}
					if (key === 'invoicing') {
						const picked = body.querySelector('input[name="db-w-provider"]:checked');
						await api.put('invoicing/settings', { provider: picked ? picked.value : '' });
					}
				}

				$view.querySelectorAll('[data-step]').forEach((li) => li.addEventListener('click', () => go(parseInt(li.dataset.step, 10))));
				const prev = $view.querySelector('[data-prev]');
				if (prev) {
					prev.addEventListener('click', () => go(self.step - 1));
				}
				$view.querySelector('[data-skip-all]').addEventListener('click', async () => {
					await api.post('setup/done', { done: true });
					window.location.hash = '#/dashboard';
				});
				$view.querySelector('[data-next]').addEventListener('click', async () => {
					try {
						await saveStep();
						if (self.step === steps.length - 1) {
							await api.post('setup/done', { done: true });
							toast(t.setupDone);
							window.location.hash = '#/dashboard';
							return;
						}
						go(self.step + 1);
					} catch (err) {
						toast(err.message, true);
					}
				});
			},
		},

		calendar: {
			start: null,

			async render() {
				$view.innerHTML = `<div class="db-loading">${esc(t.loading)}</div>`;

				const [bookings, vehicles, locations, extras, priceTypes] = await Promise.all([
					api.get('bookings'),
					api.get('vehicles'),
					api.get('locations'),
					api.get('extras'),
					api.get('price-types'),
				]);

				if (can('drivebook_bookings') && has('ical')) {
					$actions.innerHTML = `<button class="db-btn db-btn--ghost" id="db-ical">${esc(t.subscribeCalendar)}</button>`;
					$actions.querySelector('#db-ical').addEventListener('click', () => calendarFeedModal(vehicles));
				}

				const DAY = 86400000;
				const DAYS = 28;
				const DAYW = 38;
				const VEHW = 170;

				if (!this.start) {
					const s = new Date();
					s.setHours(0, 0, 0, 0);
					s.setDate(s.getDate() - 7);
					this.start = s;
				}
				const startTS = this.start.getTime();

				const parseDT = (s) => new Date(s.replace(' ', 'T'));
				// Everything the API recalculates from, so a drag never drops extras, fare, coupon or locations.
				const bookingPayload = (b, changes) => ({
					vehicle_id: b.vehicle_id,
					pickup: b.pickup,
					return: b.return,
					pickup_location: b.pickup_location || 0,
					return_location: b.return_location || 0,
					extras: (b.extras || []).map((x) => x.id),
					price_type: (b.price_type && b.price_type.id) || 0,
					coupon: b.coupon ? b.coupon.code : '',
					status: b.status,
					notes: b.notes,
					flight: b.flight || '',
					pickup_address: b.pickup_address || '',
					return_address: b.return_address || '',
					customer: b.customer,
					...changes,
				});
				const pad = (n) => String(n).padStart(2, '0');
				const fmtDT = (d) =>
					`${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())} ${pad(d.getHours())}:${pad(d.getMinutes())}:00`;

				if (!vehicles.length) {
					$view.innerHTML = `
						<div class="db-empty">
							<div class="db-empty-icon">🚗</div>
							<h3>${esc(t.emptyFleet)}</h3>
							<p class="db-muted">${esc(t.emptyFleetText)}</p>
						</div>`;
					return;
				}

				const today = new Date().toDateString();
				let header = '';
				for (let i = 0; i < DAYS; i++) {
					const d = new Date(startTS + i * DAY);
					const wd = d.getDay();
					const cls = [
						'db-cal-day',
						(wd === 0 || wd === 6) && 'is-weekend',
						d.toDateString() === today && 'is-today',
					].filter(Boolean).join(' ');
					const month = (d.getDate() === 1 || i === 0)
						? `<em>${esc(d.toLocaleDateString(LOCALE, { month: 'short' }))}</em>`
						: '';
					header += `<div class="${cls}" style="width:${DAYW}px">${month}<span>${d.getDate()}</span><small>${esc(d.toLocaleDateString(LOCALE, { weekday: 'narrow' }))}</small></div>`;
				}

				const visible = bookings.filter((b) => b.status !== 'cancelled');
				const ymd = (ts) => { const x = new Date(ts); return `${x.getFullYear()}-${pad(x.getMonth() + 1)}-${pad(x.getDate())}`; };
				const blocks = has('maintenance') ? await api.get(`maintenance?from=${ymd(startTS)}&to=${ymd(startTS + DAYS * DAY)}`) : [];

				const rows = vehicles.map((v) => {
					// A booking whose car was swapped mid-rental shows on each car for the stretch it was out.
					const bars = visible
						.flatMap((b) => (b.segments || [{ vehicle_id: b.vehicle_id, from: b.pickup, to: b.return }])
							.map((seg, i, all) => ({ b, seg, first: i === 0, last: i === all.length - 1, swapped: all.length > 1 })))
						.filter(({ seg }) => seg.vehicle_id === v.id)
						.map(({ b, seg, first, last, swapped }) => {
							const p = parseDT(seg.from).getTime();
							// A rental still active after its return time: the car is not back yet.
							const overdue = last && b.status === 'active' && parseDT(seg.to).getTime() < Date.now();
							const r = overdue ? Date.now() : parseDT(seg.to).getTime();
							const left = ((p - startTS) / DAY) * DAYW;
							const width = ((r - p) / DAY) * DAYW;
							if (left + width < 0 || left > DAYS * DAYW) {
								return '';
							}
							const cls = `db-cal-bar db-cal-bar--${esc(overdue ? 'overdue' : b.status)}${swapped ? ' is-swapped' : ''}${swapped && !last ? ' is-replaced' : ''}`;
							const tip = swapped ? ` · ${t.swappedHint}` : '';
							return `<div class="${cls}" data-booking="${b.id}" style="left:${left}px;width:${Math.max(width, 16)}px" title="${esc(b.customer.name)} · ${fmtDate(seg.from)} → ${fmtDate(seg.to)}${esc(tip)}">
								${swapped ? '' : '<span class="db-cal-h db-cal-h--l"></span>'}<span class="db-cal-label">${swapped && !first ? '🔧 ' : ''}${esc(b.customer.name)}</span>${swapped ? '' : '<span class="db-cal-h db-cal-h--r"></span>'}
							</div>`;
						})
						.join('');

					// Maintenance: grey, not draggable; open-ended runs to the end of the window.
					const maint = blocks
						.filter((m) => m.vehicle_id === v.id && m.blocks && ['scheduled', 'in_progress'].includes(m.status))
						.map((m) => {
							const p = parseDT(m.date_from).getTime();
							const r = m.date_to ? parseDT(m.date_to).getTime() : startTS + DAYS * DAY;
							const left = Math.max(0, ((p - startTS) / DAY) * DAYW);
							const width = Math.min(DAYS * DAYW, ((r - startTS) / DAY) * DAYW) - left;
							if (width <= 0) {
								return '';
							}
							return `<div class="db-cal-block" style="left:${left}px;width:${Math.max(width, 12)}px" title="🔧 ${esc(m.title)} · ${esc(label(m.status))}"><span class="db-cal-label">🔧 ${esc(m.title)}</span></div>`;
						})
						.join('');

					return `<div class="db-cal-row">
						<div class="db-cal-veh" style="width:${VEHW}px">${esc(v.name)}${v.meta.vehicle_status && v.meta.vehicle_status !== 'available' ? ' ' + vehicleStatusBadge(v.meta.vehicle_status) : ''}</div>
						<div class="db-cal-cells" data-vehicle="${v.id}" style="width:${DAYS * DAYW}px;--dayw:${DAYW}px">${maint}${bars}</div>
					</div>`;
				}).join('');

				$view.innerHTML = `
					<div class="db-panel db-cal">
						<div class="db-cal-toolbar">
							<div class="db-cal-nav">
								<button class="db-btn db-btn--ghost db-btn--sm" data-nav="-7">‹</button>
								<button class="db-btn db-btn--ghost db-btn--sm" data-nav="0">${esc(t.today)}</button>
								<button class="db-btn db-btn--ghost db-btn--sm" data-nav="7">›</button>
							</div>
							<div class="db-cal-legend">
								${['pending', 'confirmed', 'active', 'overdue', 'completed'].map((s) =>
									`<span><i class="db-cal-dot db-cal-bar--${s}"></i>${esc(label(s))}</span>`).join('')}
							</div>
						</div>
						<p class="db-muted db-cal-hint">${esc(can('drivebook_bookings') ? t.calHint : t.readOnly)}</p>
						<div class="db-cal-scroll">
							<div class="db-cal-head"><div class="db-cal-veh" style="width:${VEHW}px"></div>${header}</div>
							${rows}
						</div>
					</div>`;

				const self = this;

				$view.querySelectorAll('[data-nav]').forEach((btn) => {
					btn.addEventListener('click', () => {
						const delta = parseInt(btn.dataset.nav, 10);
						self.start = delta === 0 ? null : new Date(startTS + delta * DAY);
						self.render();
					});
				});

				$view.querySelectorAll('.db-cal-cells').forEach((cells) => {
					cells.addEventListener('click', (e) => {
						if (e.target !== cells || !can('drivebook_bookings')) {
							return;
						}
						const rect = cells.getBoundingClientRect();
						const day = Math.floor((e.clientX - rect.left) / DAYW);
						const pickup = new Date(startTS + day * DAY);
						pickup.setHours(10, 0, 0, 0);
						const ret = new Date(pickup.getTime() + DAY);
						bookingModal(
							{
								vehicle_id: parseInt(cells.dataset.vehicle, 10),
								pickup: fmtDT(pickup),
								return: fmtDT(ret),
								status: 'pending',
								customer: {},
								notes: '',
							},
							vehicles,
							locations,
							extras,
							priceTypes,
							() => self.render()
						);
					});
				});

				$view.querySelectorAll('.db-cal-bar').forEach((bar) => {
					const booking = bookings.find((b) => b.id === parseInt(bar.dataset.booking, 10));

					bar.addEventListener('pointerdown', (e) => {
						if (!can('drivebook_bookings')) {
							return;
						}
						// Dates and car of a swapped booking follow its contract: open it, don't drag.
						if (booking.segments) {
							bookingModal(booking, vehicles, locations, extras, priceTypes, () => self.render());
							return;
						}
						e.preventDefault();

						const mode = e.target.classList.contains('db-cal-h--l') ? 'l'
							: e.target.classList.contains('db-cal-h--r') ? 'r'
							: 'move';
						const startX = e.clientX;
						const startY = e.clientY;
						const origLeft = parseFloat(bar.style.left);
						const origWidth = parseFloat(bar.style.width);
						let dDays = 0;
						let dragged = false;
						let target = null;

						const onMove = (ev) => {
							const dx = ev.clientX - startX;
							const dy = ev.clientY - startY;
							if (Math.abs(dx) > 4 || Math.abs(dy) > 4) {
								dragged = true;
							}
							dDays = Math.round(dx / DAYW);
							if (mode === 'move') {
								// Over another vehicle's row: swap the vehicle, keep dates (and price).
								bar.style.pointerEvents = 'none';
								const over = document.elementFromPoint(ev.clientX, ev.clientY);
								bar.style.pointerEvents = '';
								const cells = over && over.closest('.db-cal-cells');
								const next = cells && parseInt(cells.dataset.vehicle, 10) !== booking.vehicle_id ? cells : null;
								if (next !== target) {
									target && target.classList.remove('is-drop-target');
									next && next.classList.add('is-drop-target');
									target = next;
								}
								bar.style.transform = `translateY(${dy}px)`;
								bar.style.left = (target ? origLeft : origLeft + dDays * DAYW) + 'px';
							} else if (mode === 'l') {
								const newLeft = Math.min(origLeft + dDays * DAYW, origLeft + origWidth - DAYW / 2);
								bar.style.left = newLeft + 'px';
								bar.style.width = origLeft + origWidth - newLeft + 'px';
							} else {
								bar.style.width = Math.max(origWidth + dDays * DAYW, DAYW / 2) + 'px';
							}
						};

						const onUp = async () => {
							window.removeEventListener('pointermove', onMove);
							window.removeEventListener('pointerup', onUp);

							target && target.classList.remove('is-drop-target');

							if (!dragged) {
								bookingModal(booking, vehicles, locations, extras, priceTypes, () => self.render());
								return;
							}
							if (target) {
								const vehicle = vehicles.find((v) => v.id === parseInt(target.dataset.vehicle, 10));
								if (vehicle && confirm(t.confirmMoveVehicle.replace('%s', vehicle.name))) {
									try {
										await api.put('bookings/' + booking.id, bookingPayload(booking, { vehicle_id: vehicle.id, keep_price: true }));
										toast(t.vehicleChanged);
									} catch (err) {
										toast(err.message, true);
									}
								}
								self.render();
								return;
							}
							if (dDays === 0) {
								self.render();
								return;
							}

							const pickup = parseDT(booking.pickup);
							const ret = parseDT(booking.return);
							if (mode !== 'r') {
								pickup.setDate(pickup.getDate() + dDays);
							}
							if (mode !== 'l') {
								ret.setDate(ret.getDate() + dDays);
							}

							if (ret <= pickup) {
								self.render();
								return;
							}

							try {
								await api.put('bookings/' + booking.id, bookingPayload(booking, { pickup: fmtDT(pickup), return: fmtDT(ret) }));
								toast(t.saved);
							} catch (err) {
								toast(err.message, true);
							}
							self.render();
						};

						window.addEventListener('pointermove', onMove);
						window.addEventListener('pointerup', onUp);
					});
				});
			},
		},

		settings: {
			tab: 'general',

			async render() {
				const self = this;
				const sub = window.location.hash.replace(/^#\//, '').split('/')[1];
				if (sub) {
					self.tab = sub;
				}
				$view.innerHTML = `<div class="db-loading">${esc(t.loading)}</div>`;

				const [s, vehiclesList] = await Promise.all([
					api.get('settings'),
					api.get('vehicles'),
				]);

				const currencyOpts = Object.entries(s.currencies)
					.map(([code, symbol]) => `<option value="${code}"${s.currency === code ? ' selected' : ''}>${code} (${symbol})</option>`)
					.join('');

				const tabs = [
					['general', t.tabGeneral],
					['company', t.companyTitle],
					['pricing', t.tabPricing],
					['places', t.tabPlaces],
					['rules', t.restrictions],
					['emails', t.emailsTab],
					['payments', t.payments],
					['invoicing', t.invoicing],
				].filter(([k]) => !['payments', 'invoicing'].includes(k) || has(k));
				if (cfg.pro) {
					tabs.push(['license', t.licenseTab]);
				} else if (Object.values(cfg.features || {}).some((on) => !on)) {
					tabs.push(['pro', 'CrisConnect Car Rental Pro']);
				}
				if (!tabs.some(([k]) => k === self.tab)) {
					self.tab = 'general';
				}

				$view.innerHTML = `
					<nav class="db-tabs">${tabs.map(([key, text]) => `<button type="button" data-tab="${key}">${esc(text)}</button>`).join('')}</nav>
					<div class="db-panel db-panel--pad" data-group="general">
						<form id="db-settings-form" class="db-settings-form">
							<label class="db-field"><span>${esc(t.currency)}</span>
								<select name="currency">${currencyOpts}</select></label>
							<label class="db-field"><span>${esc(t.notifyEmail)}</span>
								<input type="email" name="notify_email" value="${esc(s.notify_email)}" placeholder="${esc(s.admin_email)}">
								<small class="db-muted">${esc(t.notifyEmailHelp)}</small></label>
							<label class="db-check"><input type="checkbox" name="prices_include_tax"${s.prices_include_tax ? ' checked' : ''}> ${esc(t.pricesIncludeTax)}</label>
							<small class="db-muted">${esc(t.pricesIncludeTaxHelp)}</small>
							<label class="db-check"><input type="checkbox" name="wash_after_return"${s.wash_after_return ? ' checked' : ''}> ${esc(t.washAfterReturn)}</label>
							<small class="db-muted">${esc(t.washAfterReturnHelp)}</small>
							${has('operations') ? `<label class="db-field"><span>${esc(t.fuelEighthPrice)} (${esc(cur)})</span>
								<input type="number" name="fuel_eighth_price" min="0" step="0.01" value="${s.fuel_eighth_price || ''}" placeholder="0" style="max-width:140px">
								<small class="db-muted">${esc(t.fuelEighthPriceHelp)}</small></label>
							<label class="db-field"><span>${esc(t.fuelFlatFee)} (${esc(cur)})</span>
								<input type="number" name="fuel_flat_fee" min="0" step="0.01" value="${s.fuel_flat_fee || ''}" placeholder="0" style="max-width:140px">
								<small class="db-muted">${esc(t.fuelFlatFeeHelp)}</small></label>` : ''}
							<label class="db-check"><input type="checkbox" name="remove_data"${s.remove_data ? ' checked' : ''}> ${esc(t.removeData)}</label>
							<small class="db-muted">${esc(t.removeDataHelp)}</small>
							<div><button type="submit" class="db-btn">${esc(t.save)}</button></div>
						</form>
					</div>
					<div class="db-panel db-panel--pad db-group-gap" data-group="general" id="db-general-site"></div>
					<div class="db-panel db-panel--pad db-group-gap" data-group="general" id="db-booking-form"></div>
					<div id="db-company" data-group="company"></div>
					<div id="db-taxes" data-group="pricing"></div>
					<div id="db-seasons" data-group="pricing" class="db-group-gap"></div>
					<div id="db-price-types" data-group="pricing" class="db-group-gap"></div>
					<div id="db-discounts" data-group="pricing" class="db-group-gap"></div>
					<div id="db-coupons" data-group="pricing" class="db-group-gap"></div>
					<div id="db-locations" data-group="places"></div>
					<div id="db-extras" data-group="places" class="db-group-gap"></div>
					<div id="db-restrictions" data-group="rules"></div>
					<div id="db-emails" data-group="emails"></div>
					<div id="db-payments" data-group="payments"></div>
					<div id="db-license" data-group="license"></div>
					<div id="db-pro" data-group="pro"></div>
					<div id="db-invoicing" data-group="invoicing"></div>`;

				const showTab = (key) => {
					self.tab = key;
					$view.querySelectorAll('[data-tab]').forEach((b) => b.classList.toggle('is-active', b.dataset.tab === key));
					const activeTab = $view.querySelector('[data-tab].is-active');
					if (activeTab && activeTab.scrollIntoView) {
						activeTab.scrollIntoView({ block: 'nearest', inline: 'center' });
					}
					$view.querySelectorAll('[data-group]').forEach((el) => { el.hidden = el.dataset.group !== key; });
				};
				$view.querySelectorAll('[data-tab]').forEach((b) => b.addEventListener('click', () => showTab(b.dataset.tab)));
				showTab(self.tab);

				const drawSite = async () => {
					const st = await api.get('setup');
					const site = document.getElementById('db-general-site');
					if (!site) {
						return;
					}
					site.innerHTML = `
						<h3>${esc(t.setupBookingPage)}</h3>
						${bookingPageHtml(st)}
						<hr class="db-sep">
						<h3>${esc(t.demoData)}</h3>
						<p class="db-muted" style="margin:4px 0 10px">${esc(t.loadDemoHelp)}</p>
						<div class="db-inline-actions">
							${st.demo
								? `<button type="button" class="db-btn db-btn--sm" data-refresh-demo>${esc(t.refreshDemo)}</button><button type="button" class="db-btn db-btn--danger db-btn--sm" data-remove-demo>${esc(t.removeDemo)}</button>`
								: `<button type="button" class="db-btn db-btn--ghost db-btn--sm" data-load-demo>${esc(t.loadDemo)}</button>`}
							<a class="db-btn db-btn--ghost db-btn--sm" href="#/setup">${esc(t.setupOpen)}</a>
						</div>`;
					bindBookingPage(site, drawSite);
					const load = site.querySelector('[data-load-demo]');
					if (load) {
						load.addEventListener('click', async () => {
							load.disabled = true;
							try {
								await api.post('setup/demo');
								toast(t.demoLoadedToast);
							} catch (err) {
								toast(err.message, true);
							}
							drawSite();
						});
					}
					const rem = site.querySelector('[data-remove-demo]');
					if (rem) {
						rem.addEventListener('click', () => removeDemoData(drawSite));
					}
					const refresh = site.querySelector('[data-refresh-demo]');
					if (refresh) {
						refresh.addEventListener('click', () => refreshDemoData(drawSite));
					}
				};
				drawSite().catch((err) => toast(err.message, true));

				renderCompanyPanel(document.getElementById('db-company'), s);
				renderTaxesPanel(document.getElementById('db-taxes'));
				renderSeasonsPanel(document.getElementById('db-seasons'));
				renderPriceTypesPanel(document.getElementById('db-price-types'));
				renderDiscountsPanel(document.getElementById('db-discounts'));
				renderCouponsPanel(document.getElementById('db-coupons')).catch((err) => toast(err.message, true));
				renderLocationsPanel(document.getElementById('db-locations'));
				renderExtrasPanel(document.getElementById('db-extras'));
				renderRestrictionsPanel(document.getElementById('db-restrictions'), vehiclesList);
				renderBookingFormPanel(document.getElementById('db-booking-form'), s)
					.then(() => renderSiteKey(document.getElementById('db-booking-form'), s))
					.catch((err) => toast(err.message, true));
				renderInvoicingPanel(document.getElementById('db-invoicing')).catch((err) => toast(err.message, true));
				renderEmailsPanel(document.getElementById('db-emails')).catch((err) => toast(err.message, true));
				renderPaymentsPanel(document.getElementById('db-payments')).catch((err) => toast(err.message, true));
				if (cfg.pro) {
					renderLicensePanel(document.getElementById('db-license')).catch((err) => toast(err.message, true));
				} else {
					renderProPanel(document.getElementById('db-pro'));
				}

				document.getElementById('db-settings-form').addEventListener('submit', async (e) => {
					e.preventDefault();
					const f = e.target;
					try {
						await api.post('settings', {
							currency: f.elements.currency.value,
							notify_email: f.elements.notify_email.value.trim(),
							remove_data: f.elements.remove_data.checked,
							prices_include_tax: f.elements.prices_include_tax.checked,
							wash_after_return: f.elements.wash_after_return.checked,
							...(f.elements.fuel_eighth_price ? { fuel_eighth_price: f.elements.fuel_eighth_price.value || 0, fuel_flat_fee: f.elements.fuel_flat_fee.value || 0 } : {}),
						});
						toast(t.saved);
					} catch (err) {
						toast(err.message, true);
					}
				});
			},
		},
	};

	/* ---------- Pro modules ---------- */

	// Screens and sections added by the DriveBook Pro add-on (pro.js) register here.
	const proModules = {};

	/** Calls a Pro section when it is installed; otherwise hides the placeholder it would fill. */
	const proCall = (name) => (...args) => {
		if (proModules[name]) {
			return Promise.resolve(proModules[name](...args));
		}
		if (args[0] instanceof Element) {
			args[0].hidden = true;
		}
		return Promise.resolve();
	};

	const calendarFeedModal = proCall('calendarFeedModal');
	const fillPartnerField = proCall('fillPartnerField');
	const renderContractSection = proCall('renderContractSection');
	const renderCouponsPanel = proCall('renderCouponsPanel');
	const renderDamagesSection = proCall('renderDamagesSection');
	const renderDocumentsSection = proCall('renderDocumentsSection');
	const renderInvoicesSection = proCall('renderInvoicesSection');
	const renderInvoicingPanel = proCall('renderInvoicingPanel');
	const renderLicensePanel = proCall('renderLicensePanel');
	const renderMaintenanceSection = proCall('renderMaintenanceSection');
	const renderPaymentsPanel = proCall('renderPaymentsPanel');
	const renderPaymentsSection = proCall('renderPaymentsSection');
	const renderVehicleFinance = proCall('renderVehicleFinance');

	// Pro licence lapsed: renewal notice during the 30-day grace period, read-only notice after it.
	const proAccess = cfg.pro && cfg.pro.access;
	if (proAccess && proAccess.state !== 'active') {
		const locked = proAccess.state === 'locked';
		const banner = document.createElement('div');
		banner.className = 'db-license-banner db-alert-row--' + (locked ? 'danger' : 'warning');
		banner.setAttribute('role', 'alert');
		banner.innerHTML = `${esc(locked ? t.licenseLockedBanner : String(t.licenseGraceBanner).replace('%d', proAccess.days_left))} <a href="#/settings">${esc(t.licenseRenew)}</a>`;
		$view.before(banner);
	}

	/* ---------- Router ---------- */

	function route() {
		const name = (window.location.hash.replace(/^#\//, '') || 'dashboard').split('/')[0];
		const required = { setup: 'drivebook_settings', reports: 'drivebook_finance', partners: 'drivebook_finance',contracts: 'drivebook_bookings', customers: 'drivebook_bookings', settings: 'drivebook_settings', team: 'drivebook_team' };
		const needs = { operations: 'operations', contracts: 'contracts', reports: 'reports', partners: 'partners', team: 'team' };
		const current = views[name] && (!required[name] || can(required[name])) && (!needs[name] || has(needs[name])) ? name : 'dashboard';

		document.querySelectorAll('.db-nav a').forEach((a) => {
			a.classList.toggle('active', a.dataset.route === current);
		});

		const link = document.querySelector(`.db-nav a[data-route="${current}"]`);
		$title.textContent = link ? link.textContent.trim() : (current === 'setup' ? t.setupTitle : (cfg.productName || 'Car Rental'));
		$actions.innerHTML = '';

		Promise.resolve(views[current].render()).catch((err) => {
			$view.innerHTML = `<div class="db-empty"><h3>:(</h3><p class="db-muted">${esc(err.message)}</p></div>`;
		});
	}

	window.addEventListener('hashchange', route);
	// What the Pro add-on needs from this app.
	window.DriveBookApp = {
		$actions,
		$view,
		api,
		can,
		cfg,
		closeModal,
		cur,
		downloadCsv,
		esc,
		fetchBlob,
		fmtDate,
		has,
		isoDate,
		label,
		money,
		pct,
		route,
		signed,
		t,
		toast,
		upload,
		vehicleDetailModal,
		views,
		pro: proModules,
	};

	// Start once every script has run, so Pro screens are registered first.
	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', route);
	} else {
		route();
	}
})();
