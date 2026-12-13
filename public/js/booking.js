/* DriveBook public booking flow: search dates → available vehicles → request. */
(function () {
	'use strict';

	const cfg = window.DriveBookPublic || {};
	const t = cfg.i18n || {};
	const formCfg = cfg.form || { fields: [], terms: false, terms_url: '' };

	/** Fields chosen in Settings → Booking form; the driver's documents get their own heading. */
	function customerFieldsHtml() {
		const contact = ['phone', 'nif'];
		const field = (x) => `<div class="dbk-field"><label>${esc(x.label)}${x.required ? ' *' : ''}</label><input type="${x.type}" name="${x.key}"${x.required ? ' required' : ''}${x.type === 'text' ? ' autocomplete="off"' : ''}></div>`;
		const driver = formCfg.fields.filter((x) => !contact.includes(x.key));
		return formCfg.fields.filter((x) => contact.includes(x.key)).map(field).join('')
			+ (driver.length ? `<h4 class="dbk-subtitle">${esc(t.driverDetails)}</h4>${driver.map(field).join('')}` : '');
	}
	const root = document.getElementById('dbk-search');

	if (!root) {
		return;
	}

	const form = document.getElementById('dbk-search-form');
	const results = document.getElementById('dbk-results');

	const esc = (s) =>
		String(s ?? '').replace(/[&<>"']/g, (c) => ({
			'&': '&amp;',
			'<': '&lt;',
			'>': '&gt;',
			'"': '&quot;',
			"'": '&#39;',
		}[c]));

	/* Keep API calls on the page's own origin (see admin app note). */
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

	async function request(method, path, body) {
		const res = await fetch(restBase + path, {
			method,
			headers: { 'Content-Type': 'application/json' },
			body: body ? JSON.stringify(body) : undefined,
		});
		const data = await res.json().catch(() => null);
		if (!res.ok) {
			throw new Error((data && data.message) || res.statusText);
		}
		return data;
	}

	const fmtMoney = (n) => Number(n).toFixed(2).replace('.', ',') + ' ' + (cfg.currency || '€');

	const fmtDate = (s) => {
		const [date, time] = s.split(' ');
		const [y, m, d] = date.split('-');
		return `${d}/${m}/${y} ${(time || '').slice(0, 5)}`;
	};

	/* Code remembered from a partner link (?ref=CODE), set server-side. */
	const referralCode = () => {
		const m = document.cookie.match(/(?:^|;\s*)drivebook_ref=([A-Za-z0-9_-]+)/);
		return m ? m[1] : '';
	};

	// Back from the Stripe payment page.
	(async () => {
		const params = new URLSearchParams(window.location.search);
		// drivebook_*: Stripe sessions opened before 0.2.23 still return with the old names.
		const paidId = params.get('ccr_paid') || params.get('drivebook_paid');
		const cancelledId = params.get('ccr_pay_cancelled') || params.get('drivebook_pay_cancelled');
		const box = (title, text, ok) => {
			results.innerHTML = `
				<div class="dbk-success${ok ? '' : ' dbk-success--pending'}">
					<div class="dbk-success-icon">${ok ? '✓' : '!'}</div>
					<h3>${esc(title)}</h3>
					<p>${esc(text)}</p>
					<p class="dbk-muted">#${esc(paidId || cancelledId)}</p>
				</div>`;
			results.scrollIntoView({ block: 'center' });
		};

		if (paidId) {
			results.innerHTML = `<p class="dbk-muted">${esc(t.checkingPayment)}</p>`;
			let paid = false;
			try {
				const r = await request('GET', `public/payment-status?booking=${encodeURIComponent(paidId)}&session_id=${encodeURIComponent(params.get('session_id') || '')}`);
				paid = !!r.paid;
			} catch {
				paid = false;
			}
			box(paid ? t.paymentOkTitle : t.paymentPendingTitle, paid ? t.paymentOkText : t.paymentPendingText, paid);
		} else if (cancelledId) {
			box(t.paymentCancelledTitle, t.paymentCancelledText, false);
		}
	})();

	let lastSearch = null;
	let hasLocations = false;
	let publicExtras = [];
	let publicLocations = [];
	let publicPriceTypes = [];

	// Only offer return locations allowed by the pickup's drop-off combos.
	function syncReturnOptions() {
		const pickupSelect = form.elements.pickup_location;
		const returnSelect = form.elements.return_location;
		const pickup = publicLocations.find((l) => l.id === parseInt(pickupSelect.value, 10));
		const allowed = pickup && pickup.dropoffs.length
			? pickup.dropoffs
			: publicLocations.map((l) => l.id);
		const current = parseInt(returnSelect.value, 10);

		returnSelect.innerHTML = publicLocations
			.filter((l) => allowed.includes(l.id))
			.map((l) => `<option value="${l.id}"${l.id === current ? ' selected' : ''}>${esc(l.name)}</option>`)
			.join('');
	}

	// Location selects and extras only appear when the site configured them.
	(async () => {
		try {
			const [locations, extras, priceTypes] = await Promise.all([
				request('GET', 'public/locations'),
				request('GET', 'public/extras'),
				request('GET', 'public/price-types'),
			]);
			publicExtras = extras;
			publicLocations = locations;
			publicPriceTypes = priceTypes;

			if (!locations.length) {
				return;
			}
			hasLocations = true;
			['pickup_location', 'return_location'].forEach((name) => {
				const select = form.elements[name];
				select.innerHTML = locations
					.map((l) => `<option value="${l.id}">${esc(l.name)}</option>`)
					.join('');
				select.closest('.dbk-field').hidden = false;
			});
			form.elements.pickup_location.addEventListener('change', syncReturnOptions);
			syncReturnOptions();
		} catch {
			/* Locations/extras are optional; search still works without them. */
		}
	})();

	form.addEventListener('submit', async (e) => {
		e.preventDefault();

		const pickup = form.elements.pickup.value;
		const ret = form.elements.return.value;

		if (!pickup || !ret) {
			return;
		}

		lastSearch = {
			pickup: pickup.replace('T', ' '),
			return: ret.replace('T', ' '),
			pickup_location: hasLocations ? parseInt(form.elements.pickup_location.value, 10) || 0 : 0,
			return_location: hasLocations ? parseInt(form.elements.return_location.value, 10) || 0 : 0,
		};
		results.innerHTML = `<p class="dbk-muted">${esc(t.searching)}</p>`;

		try {
			const vehicles = await request(
				'GET',
				`public/vehicles?pickup=${encodeURIComponent(lastSearch.pickup)}&return=${encodeURIComponent(lastSearch.return)}`
					+ `&pickup_location=${lastSearch.pickup_location}&return_location=${lastSearch.return_location}`
			);
			renderResults(vehicles);
		} catch (err) {
			results.innerHTML = `<p class="dbk-error">${esc(err.message)}</p>`;
		}
	});

	function specLine(v) {
		const parts = [];
		if (v.meta.seats) {
			parts.push(`${v.meta.seats} ${t.seats}`);
		}
		if (v.meta.doors) {
			parts.push(`${v.meta.doors} ${t.doors}`);
		}
		if (v.meta.transmission) {
			parts.push(t[v.meta.transmission] || v.meta.transmission);
		}
		if (v.meta.fuel) {
			parts.push(t[v.meta.fuel] || v.meta.fuel);
		}
		return parts.join(' · ');
	}

	function renderResults(vehicles) {
		if (!vehicles.length) {
			results.innerHTML = `<p class="dbk-muted">${esc(t.noVehicles)}</p>`;
			return;
		}

		results.innerHTML = '<div class="dbk-grid">' + vehicles.map((v) => `
			<article class="dbk-card" data-id="${v.id}">
				<div class="dbk-card-media">
					${v.thumbnail
						? `<img class="dbk-card-img" src="${esc(v.thumbnail)}" alt="${esc(v.name)}" loading="lazy">`
						: '<div class="dbk-card-img dbk-card-img--placeholder">🚗</div>'}
					${(v.photos || []).length > 1 ? `<span class="dbk-photo-count">📷 ${v.photos.length}</span>` : ''}
				</div>
				<div class="dbk-card-body">
					<h3 class="dbk-card-title">${esc(v.name)}</h3>
					${v.categories.length ? `<p class="dbk-cats">${v.categories.map((c) => `<span>${esc(c)}</span>`).join('')}</p>` : ''}
					<p class="dbk-specs">${esc(specLine(v))}</p>
					<div class="dbk-price">
						<span class="dbk-price-total">${fmtMoney(v.total)}</span>
						<span class="dbk-price-days">${v.days} ${esc(v.days === 1 ? t.day : t.days)} · ${fmtMoney(v.daily_rate)}/${esc(t.day)}${v.one_way_fee ? ` + ${fmtMoney(v.one_way_fee)} ${esc(t.oneWay)}` : ''}</span>
					</div>
					<button class="dbk-btn" data-book>${esc(t.book)}</button>
				</div>
			</article>`).join('') + '</div>';

		results.querySelectorAll('[data-book]').forEach((btn) => {
			btn.addEventListener('click', () => {
				const card = btn.closest('.dbk-card');
				const vehicle = vehicles.find((v) => v.id === parseInt(card.dataset.id, 10));
				renderBookingForm(vehicle);
			});
		});
	}

	function renderBookingForm(v) {
		const hasDefaultFare = publicPriceTypes.some((p) => p.is_default);
		const fareHtml = publicPriceTypes.length ? `
					<div class="dbk-field"><label>${esc(t.fare)}</label>
						<div class="dbk-extras">${publicPriceTypes.map((p) =>
							`<label class="dbk-extra"><input type="radio" name="price_type" value="${p.id}"${p.is_default ? ' checked' : ''}> ${esc(p.name)} — ${p.mode === 'per_day' ? fmtMoney(p.amount) + '/' + esc(t.day) : '+' + p.amount + '%'}</label>`).join('')}${hasDefaultFare ? '' : `<label class="dbk-extra"><input type="radio" name="price_type" value="0" checked> ${esc(t.noFare)}</label>`}</div>
					</div>` : '';

		const extrasHtml = publicExtras.length ? `
					<div class="dbk-field"><label>${esc(t.extras)}</label>
						<div class="dbk-extras">${publicExtras.map((x) =>
							`<label class="dbk-extra"><input type="checkbox" name="extras" value="${x.id}"> ${esc(x.name)} — ${fmtMoney(x.price)}${x.price_type === 'per_day' ? '/' + esc(t.day) : ''}</label>`).join('')}</div>
					</div>` : '';

		results.innerHTML = `
			<div class="dbk-booking">
				<button type="button" class="dbk-link" id="dbk-back">← ${esc(t.back)}</button>
				${(v.photos || []).length ? `
				<div class="dbk-gallery">
					<img class="dbk-gallery-main" src="${esc(v.photos[0].url)}" alt="${esc(v.name)}">
					${v.photos.length > 1 ? `<div class="dbk-gallery-thumbs">${v.photos.map((ph, i) =>
						`<button type="button" data-src="${esc(ph.url)}" class="${i === 0 ? 'is-active' : ''}"><img src="${esc(ph.thumb || ph.url)}" alt=""></button>`).join('')}</div>` : ''}
				</div>` : ''}
				<h3>${esc(t.bookingFor)} ${esc(v.name)}</h3>
				<p class="dbk-summary">${esc(fmtDate(lastSearch.pickup))} → ${esc(fmtDate(lastSearch.return))} · <strong id="dbk-sum-total">${fmtMoney(v.total)}</strong> (${v.days} ${esc(v.days === 1 ? t.day : t.days)})${v.tax ? ` · ${esc(String(v.tax.name).replace(/\(?\s*\d+(?:[.,]\d+)?\s*%\s*\)?/g, '').trim())} ${v.tax.rate}% ${esc(t.included)}` : ''}${v.deposit ? ` · ${esc(t.deposit)}: ${fmtMoney(v.deposit)}` : ''}</p>
				<form id="dbk-booking-form" class="dbk-booking-form">
					<input type="text" name="website" class="dbk-hp" tabindex="-1" autocomplete="off" aria-hidden="true">${fareHtml}${extrasHtml}
					<div class="dbk-field"><label>${esc(t.name)} *</label><input type="text" name="name" required></div>
					<div class="dbk-field"><label>${esc(t.email)} *</label><input type="email" name="email" required></div>
					${customerFieldsHtml()}
					${['pickup', 'return'].map((k) => (publicLocations.find((l) => l.id === lastSearch[k + '_location']) || {}).address_required
						? `<div class="dbk-field"><label>${esc(t[k + 'Address'])} *</label><input type="text" name="${k}_address" required maxlength="160" autocomplete="off"></div>` : '').join('')}
					<div class="dbk-field"><label>${esc(t.flight)}</label><input type="text" name="flight" autocomplete="off" maxlength="12" placeholder="TP1689" style="text-transform:uppercase"></div>
					<div class="dbk-field"><label>${esc(t.notes)}</label><textarea name="notes" rows="3"></textarea></div>
					${cfg.coupons ? `<div class="dbk-field"><label>${esc(t.couponCode)}</label><input type="text" name="coupon" autocomplete="off" maxlength="40" style="text-transform:uppercase"><small class="dbk-muted" id="dbk-coupon-msg"></small></div>` : ''}
					${cfg.partners ? `<div class="dbk-field"><label>${esc(t.partnerCode)}</label><input type="text" name="partner_code" value="${esc(referralCode())}" autocomplete="off" maxlength="32" style="text-transform:uppercase"><small class="dbk-muted" id="dbk-partner-msg"></small></div>` : ''}
					${formCfg.terms ? `<label class="dbk-extra dbk-terms"><input type="checkbox" name="terms_accepted" required> ${esc(t.acceptTerms)} *${formCfg.terms_url ? ` · <a href="${esc(formCfg.terms_url)}" target="_blank" rel="noopener">${esc(t.readTerms)}</a>` : ''}</label>` : ''}
					<p class="dbk-error" id="dbk-form-error" hidden></p>
					<button type="submit" class="dbk-btn">${esc(t.submit)}</button>
				</form>
			</div>`;

		document.getElementById('dbk-back').addEventListener('click', () => form.requestSubmit());

		results.querySelectorAll('.dbk-gallery-thumbs button').forEach((btn) => {
			btn.addEventListener('click', () => {
				results.querySelector('.dbk-gallery-main').src = btn.dataset.src;
				results.querySelectorAll('.dbk-gallery-thumbs button').forEach((b) => b.classList.toggle('is-active', b === btn));
			});
		});

		// Live total: recompute the quote when extras or fare change.
		const bookingForm = document.getElementById('dbk-booking-form');

		const couponInput = bookingForm.elements.coupon || null;
		if (couponInput) {
			couponInput.addEventListener('change', () => updateTotal());
		}

		async function updateTotal() {
			const extrasCsv = [...bookingForm.querySelectorAll('input[name="extras"]:checked')].map((i) => i.value).join(',');
			const fare = bookingForm.querySelector('input[name="price_type"]:checked');
			try {
				const q = await request(
					'GET',
					`quote?vehicle_id=${v.id}&pickup=${encodeURIComponent(lastSearch.pickup)}&return=${encodeURIComponent(lastSearch.return)}`
						+ `&pickup_location=${lastSearch.pickup_location}&return_location=${lastSearch.return_location}&extras=${extrasCsv}`
						+ `&price_type=${fare ? fare.value : 0}`
						+ (couponInput && couponInput.value.trim() ? `&coupon=${encodeURIComponent(couponInput.value.trim())}` : '')
				);
				document.getElementById('dbk-sum-total').textContent = fmtMoney(q.total);
				if (couponInput) {
					document.getElementById('dbk-coupon-msg').textContent = q.coupon
						? `✓ ${t.couponApplied} −${fmtMoney(q.coupon.amount)}`
						: (q.coupon_error || '');
				}
			} catch {
				/* Keep the previous total when the quote call fails. */
			}
		}

		bookingForm.querySelectorAll('input[name="extras"], input[name="price_type"]').forEach((el) => {
			el.addEventListener('change', updateTotal);
		});

		const partnerInput = bookingForm.elements.partner_code;
		if (partnerInput) {
			const checkPartner = async () => {
				const msg = document.getElementById('dbk-partner-msg');
				const code = partnerInput.value.trim();
				if (!code) {
					msg.textContent = '';
					return;
				}
				try {
					const r = await request('GET', 'public/partner-code?code=' + encodeURIComponent(code));
					msg.textContent = r.valid ? `✓ ${t.partnerOk} ${r.name}` : t.partnerBad;
				} catch {
					msg.textContent = '';
				}
			};
			partnerInput.addEventListener('change', checkPartner);
			checkPartner();
		}

		document.getElementById('dbk-booking-form').addEventListener('submit', async (e) => {
			e.preventDefault();

			const f = e.target;
			const submitBtn = f.querySelector('button[type="submit"]');
			const errorBox = f.querySelector('#dbk-form-error');

			submitBtn.disabled = true;
			errorBox.hidden = true;

			try {
				const res = await request('POST', 'public/bookings', {
					vehicle_id: v.id,
					pickup: lastSearch.pickup,
					return: lastSearch.return,
					pickup_location: lastSearch.pickup_location,
					return_location: lastSearch.return_location,
					extras: [...f.querySelectorAll('input[name="extras"]:checked')].map((i) => parseInt(i.value, 10)),
					price_type: (() => {
						const fare = f.querySelector('input[name="price_type"]:checked');
						return fare ? parseInt(fare.value, 10) || 0 : 0;
					})(),
					website: f.elements.website.value,
					partner_code: f.elements.partner_code ? f.elements.partner_code.value.trim() : undefined,
					coupon: f.elements.coupon ? f.elements.coupon.value.trim() : undefined,
					notes: f.elements.notes.value,
					flight: f.elements.flight.value.trim(),
					pickup_address: f.elements.pickup_address ? f.elements.pickup_address.value.trim() : undefined,
					return_address: f.elements.return_address ? f.elements.return_address.value.trim() : undefined,
					language: navigator.language || '',
					customer: {
						name: f.elements.name.value.trim(),
						email: f.elements.email.value.trim(),
						...Object.fromEntries(formCfg.fields.map((x) => [x.key, f.elements[x.key].value.trim()])),
					},
					terms_accepted: f.elements.terms_accepted ? f.elements.terms_accepted.checked : undefined,
				});

				if (res.checkout_url) {
					results.innerHTML = `<div class="dbk-success"><h3>${esc(t.redirectingToPay)}</h3><p class="dbk-muted">#${res.id}</p></div>`;
					window.location.href = res.checkout_url;
					return;
				}

				results.innerHTML = `
					<div class="dbk-success">
						<div class="dbk-success-icon">✓</div>
						<h3>${esc(t.successTitle)}</h3>
						<p>${esc(t.successText)}</p>
						<p class="dbk-muted">#${res.id}</p>
					</div>`;
			} catch (err) {
				submitBtn.disabled = false;
				errorBox.textContent = err.message;
				errorBox.hidden = false;
			}
		});
	}
})();
