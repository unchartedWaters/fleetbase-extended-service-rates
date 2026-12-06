import Controller from '@ember/controller';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { route } from '../../utils/route-names';

export default class ProfilesDetailsController extends Controller {
    @service hostRouter;
    @service ratingApi;
    @service notifications;
    @service intl;

    @action edit() {
        return this.hostRouter.transitionTo(route('profiles.edit'), this.model.key);
    }

    @action async rename(name) {
        await this.ratingApi.put(`admin/profiles/${this.ratingApi.segment(this.model.key)}/name`, { name });
        this.notifications.success(this.intl.t('extended-service-rates.console.profile.renamed', { name }));

        return this.hostRouter.refresh();
    }

    @action async remove() {
        await this.ratingApi.put(`admin/profiles/${this.ratingApi.segment(this.model.key)}/archived`, { archived: true });
        this.notifications.success(this.intl.t('extended-service-rates.console.profile.deleted', { name: this.model.profile.name }));

        return this.hostRouter.transitionTo(route('profiles.index'));
    }

    @action duplicate() {
        return this.hostRouter.transitionTo(route('new-profile'), { queryParams: { from: this.model.key } });
    }

    @action preview() {
        return this.hostRouter.transitionTo(route('preview'), { queryParams: { profile: this.model.key, customer: null } });
    }
}
