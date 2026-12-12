import Service, { inject as service } from '@ember/service';

// The console's calls to the extension's admin endpoints (server/src/routes.php). A refusal is
// the server's body, which carries `refused` (not-found, invalid, outdated, stale, large-change,
// forbidden); fetch's rawError keeps the body but not the status. Anything else, such as a
// network failure, becomes { refused: 'error', message }.
export const NAMESPACE = 'extended-service-rates/int/v1';

const OPTIONS = { namespace: NAMESPACE, rawError: true };

function refusal(error) {
    if (error && typeof error === 'object' && typeof error.refused === 'string') {
        return error;
    }

    const message = typeof error === 'string' ? error : (error?.message ?? error?.errors?.[0] ?? error?.error ?? null);

    return { refused: 'error', message: typeof message === 'string' ? message : null };
}

// The API for a component the console renders outside the engine (the slots on Fleet-Ops pages):
// the host has no `rating-api` service, so one is made from the host's own `fetch`.
export function ratingApiFor(owner) {
    return owner.lookup('service:rating-api') ?? new RatingApiService(owner);
}

export default class RatingApiService extends Service {
    @service fetch;

    #form = null;

    // The editor's field spec (GET admin/form) is the same for every profile, so it is asked
    // for once. A failed request is asked again next time.
    form() {
        if (this.#form === null) {
            this.#form = this.get('admin/form').catch((refusal) => {
                this.#form = null;

                return Promise.reject(refusal);
            });
        }

        return this.#form;
    }

    #calendars = null;

    // The holiday calendars the editor fills holiday lists from: the catalog of countries and
    // regions, asked for once like the form, and the dates of one country and region for some
    // years.
    holidayCalendars = {
        catalog: () => {
            if (this.#calendars === null) {
                this.#calendars = this.get('admin/holiday-calendars').catch((refusal) => {
                    this.#calendars = null;

                    return Promise.reject(refusal);
                });
            }

            return this.#calendars;
        },
        holidays: (country, region, years) => this.get(`admin/holiday-calendars/${this.segment(country)}`, { region, years: years.join(',') }),
    };

    // The order form's inputs (GET admin/order-form-options): { enabled, rating_methods: [{ key, name }],
    // rows: [{ uuid, label }] (the customer's rate-list rows, empty without a customer or rows),
    // attributes: [{ key, label, type }] }.
    orderFormOptions(customerUuid) {
        return this.get('admin/order-form-options', { customer: customerUuid ?? '' });
    }

    // What each service adds to the order being filled in (POST admin/order-form/service-prices, the body
    // is the quote request: payload, distance, scheduled_at, meta): { prices: { key: { amount, currency }|null } }.
    servicePrices(body) {
        return this.post('admin/order-form/service-prices', body);
    }

    // How an order was priced (GET admin/orders/{order}/rating): { order_uuid, status: priced|failed|skipped|none,
    // quote: { uuid, amount, currency }|null, problem: { key, params }|null, profile: { key, version }|null, source }.
    // The retry (POST, same path) answers with the same shape and is refused when the order is already
    // priced or the user may not.
    orderRating(orderId) {
        return this.get(`admin/orders/${this.segment(orderId)}/rating`);
    }

    retryOrderRating(orderId) {
        return this.post(`admin/orders/${this.segment(orderId)}/rating`);
    }

    // The charges dispatchers add to an order after it is priced: { charges: [...], offered: [{ key, name,
    // quantity, entered }] }. Adding takes { charge_key, quantity?, amount? (minor units), line_name?, note? };
    // a charge already on an invoice can't be removed.
    orderCharges(orderId) {
        return this.get(`admin/orders/${this.segment(orderId)}/manual-charges`);
    }

    addOrderCharge(orderId, body) {
        return this.post(`admin/orders/${this.segment(orderId)}/manual-charges`, body);
    }

    removeCharge(uuid) {
        return this.delete(`admin/manual-charges/${this.segment(uuid)}`);
    }

    // The default profile settings (GET/PUT admin/settings): { default_profile: key|null,
    // order_rating_enabled, profiles: [{ key, name }] }. A save takes either or both of the first two.
    settings() {
        return this.get('admin/settings');
    }

    saveSettings(body) {
        return this.put('admin/settings', body);
    }

    segment(value) {
        return encodeURIComponent(String(value));
    }

    get(path, query = {}) {
        return this.fetch.get(path, query, { ...OPTIONS }).catch((error) => Promise.reject(refusal(error)));
    }

    post(path, data = {}) {
        return this.fetch.post(path, data, { ...OPTIONS }).catch((error) => Promise.reject(refusal(error)));
    }

    put(path, data = {}) {
        return this.fetch.put(path, data, { ...OPTIONS }).catch((error) => Promise.reject(refusal(error)));
    }

    delete(path, data = {}) {
        return this.fetch.delete(path, data, { ...OPTIONS }).catch((error) => Promise.reject(refusal(error)));
    }
}
