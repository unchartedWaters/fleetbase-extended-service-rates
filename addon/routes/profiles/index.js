import Route from '@ember/routing/route';
import { inject as service } from '@ember/service';

export default class ProfilesIndexRoute extends Route {
    @service ratingApi;

    async model() {
        const [{ profiles }, settings] = await Promise.all([this.ratingApi.get('admin/profiles'), this.ratingApi.settings()]);

        // A deleted profile is only archived: it is kept apart, and can be restored.
        return { profiles: profiles.filter((profile) => !profile.archived), removed: profiles.filter((profile) => profile.archived), settings };
    }
}
