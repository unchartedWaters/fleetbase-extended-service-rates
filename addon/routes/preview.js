import Route from '@ember/routing/route';
import { inject as service } from '@ember/service';

// The quote preview for one profile (?profile, the company default by default), with its customers to
// choose from: the first page of them, and the one asked for (?customer) when it is further on.
// Others are found by searching.
export default class PreviewRoute extends Route {
    @service ratingApi;

    queryParams = { profile: { refreshModel: true }, customer: { refreshModel: true } };

    async model({ profile, customer }) {
        const [{ profiles: all }, settings] = await Promise.all([this.ratingApi.get('admin/profiles'), this.ratingApi.settings().catch(() => null)]);
        const profiles = all.filter((profile) => !profile.archived);
        const fallback = profiles.find((item) => item.key === settings?.default_profile) ?? profiles[0];
        const key = profiles.some((item) => item.key === profile) ? profile : fallback?.key;
        if (!key) {
            return { profiles, key: null };
        }
        const segment = this.ratingApi.segment(key);
        const [shown, page] = await Promise.all([this.ratingApi.get(`admin/profiles/${segment}`), this.ratingApi.get('admin/rate-lists', { profile: key, page: 1 })]);
        const customers = [...page.customers];
        if (customer && !customers.some((item) => item.uuid === customer)) {
            const details = await this.ratingApi.get(`admin/rate-lists/${this.ratingApi.segment(customer)}`);
            if (details.profile.key === key) {
                customers.unshift({ uuid: details.uuid, name: details.name });
            }
        }

        return { profiles, key, profile: shown, customers, customer: customers.some((item) => item.uuid === customer) ? customer : null };
    }
}
