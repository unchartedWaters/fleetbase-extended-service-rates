import Controller from '@ember/controller';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { route } from '../../utils/route-names';

export default class ProfilesIndexController extends Controller {
    @service hostRouter;
    @service ratingApi;
    @service notifications;
    @service intl;

    @action async saveSettings(body) {
        await this.ratingApi.saveSettings(body);
        this.notifications.success(this.intl.t('extended-service-rates.settings.saved'));

        return this.hostRouter.refresh();
    }

    @action async restore(key) {
        await this.ratingApi.put(`admin/profiles/${this.ratingApi.segment(key)}/archived`, { archived: false });
        this.notifications.success(this.intl.t('extended-service-rates.console.profiles.restored'));

        return this.hostRouter.refresh();
    }

    @action open(key) {
        return this.hostRouter.transitionTo(route('profiles.details'), key);
    }

    @action create() {
        return this.hostRouter.transitionTo(route('new-profile'));
    }
}
