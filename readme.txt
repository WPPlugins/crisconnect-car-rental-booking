=== CrisConnect Car Rental Booking & Fleet ===
Contributors: crisconnect
Tags: car rental, booking, fleet, rent a car, reservations
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 8.2
Stable tag: 0.2.45
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Car rental management for WordPress: fleet, bookings without overbooking, pricing rules, a public booking form and customer emails.

== Description ==

CrisConnect Car Rental Booking & Fleet is a modern car rental (rent-a-car) plugin for WordPress. Manage your fleet, take bookings online with a real availability engine (no overbooking), set seasonal prices and run everything from a clean dedicated dashboard that also works on your phone.

Need signed contracts, certified invoices and online payments? The [CrisConnect Car Rental Pro](https://crisconnect.pt/loja/crisconnect-car-rental?utm_source=wordpress.org&utm_medium=readme-top&utm_campaign=pro) add-on adds them on top of this free plugin.

= A back office that does not feel like WordPress =

One menu entry opens a dedicated app: Dashboard, Fleet, Bookings, Customers, Calendar and Settings. A setup assistant guides you through the first steps, and one click loads demo data so you can explore before adding your own.

= What is included =

* **Fleet** – unlimited vehicles with photos and gallery, specifications, categories, status, mileage, insurance and inspection dates with alerts
* **Availability engine** – overlapping bookings are refused on the server; back-to-back rentals work as expected
* **Bookings** – pending, confirmed, active, completed and cancelled, with the price locked at booking time
* **Pricing** – daily rates with a price per day by rental length for each vehicle (for example 50 € a day, 45 € from 4 days), seasons for the whole fleet or chosen vehicles, duration discounts, fares (for example insurance packages), extras, one-way fees, taxes included or added, deposits
* **Pickup and return locations** – with one-way fees and allowed drop-off combinations
* **Booking rules** – minimum and maximum days, closed dates, arrival and departure weekdays
* **Public booking form** – the `[crisconnect_car_rental]` shortcode: date search, available vehicles with photos and prices, booking request with anti-spam
* **Customers and drivers** – customer records linked to bookings, with rental history and additional drivers
* **Emails** – HTML emails with your logo and colour: request received, booking confirmed, booking cancelled, reminders before pickup and before return
* **Calendar** – a 4-week timeline of the whole fleet
* **Customer language** – each booking can be in Portuguese, English or French, and the customer's emails follow it
* **Translation-ready** – Portuguese (pt_PT) included

= Pro add-on =

A separate add-on, sold at [crisconnect.pt](https://crisconnect.pt/loja/crisconnect-car-rental?utm_source=wordpress.org&utm_medium=readme&utm_campaign=pro), adds the modules a rental company needs for the day-to-day: digital contracts in PDF signed on screen or by link, invoicing through certified invoicing programs (InvoiceXpress, Moloni, Vendus, TOConline or your own), online payments with Stripe, the daily deliveries and collections board, maintenance and expenses, profit reports per vehicle, partners with commissions, team roles and permissions, a private document archive, damage reports, discount coupons and calendar sync.

Everything listed under "What is included" is free and stays free. The free plugin does not contain locked features.

== Installation ==

1. Install CrisConnect Car Rental Booking & Fleet from the Plugins screen, or upload it to `/wp-content/plugins/crisconnect-car-rental-booking/`.
2. Activate the plugin.
3. Open the **Car Rental** menu. The setup assistant asks for your company details, currency and tax rate, and creates the booking page for you.
4. Add your vehicles, or load the demo data to explore first.

== Frequently Asked Questions ==

= What does the Pro add-on add? =

Digital contracts signed on screen or by link, certified invoices through InvoiceXpress, Moloni, Vendus or TOConline, Stripe payments, the deliveries and collections board, maintenance and expenses, reports per vehicle, partners with commissions, team roles, a document archive, damage reports, coupons and calendar sync. Everything in the free plugin keeps working without it. See [CrisConnect Car Rental Pro](https://crisconnect.pt/loja/crisconnect-car-rental?utm_source=wordpress.org&utm_medium=faq&utm_campaign=pro).

= Does it prevent overbooking? =

Yes. Availability is enforced on the server: two customers can never book the same vehicle for overlapping periods.

= Where do I put the booking form? =

The setup assistant can create the page for you. You can also add the `[crisconnect_car_rental]` shortcode to any page.

= Can I customise the public booking form? =

Yes. Copy `public/templates/search.php` into your theme as `drivebook/search.php` and adjust the markup.

= Does it work in my country and currency? =

Yes. You choose the currency and define your own tax rates, and prices can include tax or have it added.

= Where do booking notifications go? =

To the email set in Car Rental › Settings (by default the site admin email). Customers receive their emails at the address they give when booking.

= Does the plugin connect to external services? =

The free plugin does not send data anywhere. With the Pro add-on, and only when you configure them, the site talks to the services you choose: your invoicing program (InvoiceXpress, Moloni, Vendus or TOConline), Stripe for online payments, and the CrisConnect licence server to validate your licence and deliver updates.

== Screenshots ==

1. Dashboard: fleet, bookings and what needs attention today
2. Calendar timeline of the fleet
3. Bookings list with search and filters
4. Booking window with live availability and price
5. Fleet with plates, categories and daily rates
6. Seasons, price types and duration discounts
7. Locations, fees between locations and out-of-hours fee
8. Extras with photos, prices and limits
9. Public booking form on your website, with the available vehicles
10. Booking form settings: customer fields, terms and button colour

== Changelog ==

= 0.2.45 =
* Plugins list: "Pro version" link; Dashboard card about the Pro add-on (can be hidden); booking window shows where contracts, invoices and online payments come from.
* Links to the Pro page use the new store address.
* New screenshots.

= 0.2.44 =
* Settings → Booking form → "Button colour": the colour of the buttons and highlights of the public booking form.
* Booking summary: the tax name no longer repeats the rate (e.g. "VAT 22 % 22%").

= 0.2.37 – 0.2.43 =
* Location fee promotion: a lower location fee for chosen locations, minimum days, bookings made until a date and, optionally, chosen partners.
* Special dates fee at pickup and/or return on listed days every year.
* Partners: the share of the total the partner collects is recorded as paid; partner API bookings record what the partner already charged.
* Maintenance records marked paid or unpaid.
* The admin sends at most 4 requests at a time, so busy shared hosting no longer drops the last settings panels.
* Bookings list shows the booking date.

= 0.2.36 =
* `/public/models`: the "from" price is the lowest a day can cost (prices by duration and duration discounts, 1 to 30 days).
* Public booking with a Pro add-on older than 0.2.30: after paying, the customer goes back to the booking page instead of getting an error.
* Drive@Me bridge: records when each API key was last used (wp drivebook-driveme usage), to know when the old API can be switched off.

= 0.2.35 =
* Extras: a photo for each one, shown to customers (public API `image`), and "Customer chooses quantity". Only those extras take more than one, each charged; the rest count one at most.
* Drive@Me bridge: extras the Vik marked as per unit (child seats, extra driver…) are charged per unit, and `allow_multiple` reads the Vik setting the right way round. `to-platform` also copies each extra's photo and quantity setting.

= 0.2.34 =
* `GET /public/models`: the fleet without dates, one row per model (units, lowest daily rate, photos, card), for catalogue pages.
* Every vehicle row has `model_id`, a stable number for a model (its oldest unit). A booking for it goes to a free unit of that model.
* `/quote` takes extras with quantities ("13:2,9:1").
* Settings → Booking form → "Booking website key", for a booking site outside WordPress. Its server sends the key in X-DriveBook-Site-Key, so its bookings are not held to the per-visitor limit.

= 0.2.33 =
* Extras can be booked more than once (e.g. two child seats): the public API takes `extras` as {id: quantity} as well as a list of IDs, and the price is unit price × days × quantity, capped by the extra's maximum.
* With the Pro add-on: Settings → Payments → "Other websites customers can return to after paying". A booking site outside WordPress can send `return_url` with the public booking, and after Stripe the customer goes back there. Any other address goes back to the booking page.

= 0.2.32 =
* Vehicle card: "Model on the website" (units with the same model are one choice), category line, features (one per line) and a description for customers. The public API returns them, and `?group=1` lists one row per model with how many units are free.
* A public booking for a unit that was just taken moves to a free unit of the same model instead of failing.
* Locations → "Fees between locations": a fee for a pickup → return pair, also when both are the same place, one way or both ways.
* Locations → "Out-of-hours fee": a time window (it may cross midnight) with a fee at pickup and at return, a maximum per booking, and optional locations and vehicles. It is added to the location fee.
* Extras can be mandatory (always in the price) and limited to chosen vehicles. `/public/extras?vehicle_id=` lists the extras of that vehicle.
* Without these settings, prices stay exactly as before.

= 0.2.31 =
* With the Pro add-on: Settings → Company has "Contract extensions": choose whether the customer signs each extension by default (or it is recorded as agreed, no new signature) and a note pre-filled on every extension.

= 0.2.30 =
* Availability with an invalid coupon (website and partner API) now lists the vehicles at the normal price, each with coupon_error explaining why; creating a booking with that coupon is still refused.

= 0.2.29 =
* With the Pro add-on: a signed contract can be extended. Change the return date or price in the booking, then record the extension on the contract; the customer signs it through a secure link (or it is recorded as agreed without a signature). The signed contract never changes; the PDF lists every extension.
* With the Pro add-on: Vendus invoice-receipts list each payment method when the booking was paid in parts, and the connection test warns when the Vendus API register is in test mode.

= 0.2.28 =
* Pickup and return locations can ask for the customer's hotel or address ("Delivery to a hotel or address"): the booking form asks for it, the booking keeps it and the partner API lists those locations with address_required.
* With the Pro add-on: each coupon chooses what it discounts, the whole booking (default) or the rental only (extras and fees keep their price).

= 0.2.27 =
* The booking editor shows the booking number in its title ("Edit booking #91").

= 0.2.26 =
* Coupons discount the rental only (from 0.2.28 this is an option per coupon).

= 0.2.25 =
* Partner API: the coupon now applies to the prices in availability (it was only applied in quote); an unknown coupon returns an error there too.

= 0.2.24 =
* Booking form: a tax named with its rate (e.g. "IVA 22%") no longer shows the rate twice; the fare without extra cover has a name instead of "—".
* The booking request email tells the customer the booking is confirmed once the deposit is paid, when online payment is on.
* "Test connection" for Stripe works with restricted keys.

= 0.2.23 =
* The menu and every name a visitor or partner sees now say CrisConnect Car Rental (new [crisconnect_car_rental] shortcode; [drivebook_search] keeps working).

= 0.2.22 =
* Small fixes.

= 0.2.21 =
* Product name in the menu footer.

= 0.2.20 =
* Translations and small fixes.

= 0.2.19 =
* Extras can have a maximum price per booking (e.g. a regional tax charged for 10 days at most).

= 0.2.18 =
* Product name CrisConnect Car Rental in every screen, email and document.

= 0.2.17 =
* Renamed to CrisConnect Car Rental Booking & Fleet; slug and text domain crisconnect-car-rental-booking.

= 0.2.16 =
* Plugin name: CrisConnect Car Rental Booking & Fleet (slug crisconnect-car-rental-booking).
* Translations are loaded by WordPress (translate.wordpress.org); REST permission checks written out explicitly.

= 0.2.15 =
* Extras: own VAT rate and a "fee" flag (fees such as a regional tax).

= 0.2.14 =
* Translation for the the Pro add-on 0.2.12 contract mileage message.

= 0.2.13 =
* Bookings made through the the Pro add-on partner API are recorded with the source "partner".

= 0.2.12 =
* Bookings list: click a column title to sort by it (again to reverse).
* Booking: optional exact delivery and collection address (hotel, street).
* Customer: place of birth.

= 0.2.11 =
* Settings: field for a fixed missing-fuel fee, used by the Pro add-on instead of a price per 1/8 of a tank.

= 0.2.10 =
* Booking form: long location names no longer push fields out of the window.

= 0.2.9 =
* Phone numbers typed without country code get the customer's country code; +351 only for Portugal or an unknown country.
* Each booking lists the emails sent to the customer (date, subject, address).

= 0.2.8 =
* A booking without a language uses the customer's country (France: French; Portugal, Brazil: Portuguese; others: English).
* Portuguese phone numbers typed without country code are saved with +351.

= 0.2.7 =
* Translations for the rental line that the Pro add-on 0.2.7 adds to contracts of bookings without a price breakdown.

= 0.2.6 =
* Settings: price per missing eighth of fuel (used by the Pro add-on) and the lessor signature or company stamp for contracts.

= 0.2.5 =
* Translations for the Pro yearly archive.

= 0.2.4 =
* Bookings list: filter by booking number or customer, pickup date, return date, vehicle and status.

= 0.2.3 =
* Customer language: French (emails, contract and signing page), with French contract terms in Settings.

= 0.2.2 =
* Customer place of issue of the ID document; address and ID document can be filled in on the booking.
* Drivers record the licence issue date.

= 0.2.1 =
* Editing a booking keeps the agreed total; staff can type an agreed total or switch to the calculated price.
* Bookings can be opened straight from a link (#/bookings/ID).

= 0.2.0 =
* First public release.

== Upgrade Notice ==

= 0.2.22 =
With the Pro add-on, update it to 0.2.22 at the same time.

= 0.2.21 =
Small fix. With the Pro add-on, update it to 0.2.21 at the same time.

= 0.2.20 =
With the Pro add-on, update it to 0.2.20 at the same time.

= 0.2.19 =
Maximum price for extras. With the Pro add-on, update it to 0.2.19 at the same time.

= 0.2.18 =
New product name in the screens. With the Pro add-on, update it to 0.2.18 at the same time.

= 0.2.17 =
New name and text domain. With the Pro add-on, update it to 0.2.16 at the same time.

= 0.2.16 =
WordPress.org review changes. With the Pro add-on, update Pro to 0.2.15 too (it now carries the Portuguese and French translations).

= 0.2.15 =
VAT rate per extra and fee flag.

= 0.2.14 =
Goes with the Pro add-on 0.2.12.

= 0.2.13 =
Required by the Pro add-on 0.2.11 (partner API).

= 0.2.12 =
Sortable bookings list, exact delivery/collection address and place of birth.

= 0.2.11 =
Optional fixed fee for missing fuel (the Pro add-on).

= 0.2.10 =
Fixes the booking form layout with long location names.

= 0.2.9 =
Country code on phone numbers from the customer's country, and the emails sent listed on each booking.

= 0.2.8 =
Customer language from the country and +351 on Portuguese phone numbers.

= 0.2.7 =
Small update that goes with the Pro add-on 0.2.7.

= 0.2.6 =
Small update that goes with the Pro add-on 0.2.6.

= 0.2.5 =
Small update that goes with the Pro add-on 0.2.5.

= 0.2.4 =
Adds filters to the bookings list.

= 0.2.3 =
Adds French as a customer language.

= 0.2.2 =
Adds the ID document place of issue and the driver licence issue date (database update runs automatically).

= 0.2.1 =
Editing a booking no longer recalculates its price.

= 0.2.0 =
First public release.
