import Controller from '@ember/controller';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { route } from '../../../utils/route-names';

export default class ProfilesDetailsCustomersController extends Controller {
    @service hostRouter;
    @service ratingApi;

    queryParams = ['page', 'q', 'stale', 'sort'];
    page = 1;
    q = '';
    stale = false;
    sort = 'name';

    @action searchContacts(text) {
        return this.ratingApi.get('admin/contacts', { profile: this.model.profile.key, q: text });
    }

    // Puts the customer on this profile, then opens it to set its own values and rate lists.
    @action async addContact(contact) {
        const saved = await this.ratingApi.put(`admin/customers/${this.ratingApi.segment(contact)}`, { profile: this.model.profile.key });

        return this.open(saved.uuid);
    }

    @action open(uuid) {
        return this.hostRouter.transitionTo(route('customers.details'), uuid);
    }

    @action goTo(page) {
        return this.hostRouter.transitionTo({ queryParams: { page } });
    }

    // A change of search, filter or sort starts again at the first page.
    @action filter(changes) {
        return this.hostRouter.transitionTo({ queryParams: { ...changes, page: 1 } });
    }
}
