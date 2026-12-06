import Controller from '@ember/controller';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { tracked } from '@glimmer/tracking';
import { route } from '../utils/route-names';

export default class NewProfileController extends Controller {
    @service ratingApi;
    @service hostRouter;
    @service notifications;
    @service intl;

    queryParams = ['from'];
    from = null;
    @tracked sample = null;
    dirty = false;

    get definition() {
        return this.sample?.definition ?? this.model.definition;
    }

    get startName() {
        return this.sample?.name ?? this.model.startName;
    }

    // The editor is drawn again from the sample, so edits to the one before are dropped.
    @action pick(sample) {
        this.sample = sample;
        this.dirty = false;
    }

    @action setDirty(dirty) {
        this.dirty = dirty;
    }

    @action async save(payload) {
        const created = await this.ratingApi.post('admin/profiles', payload);
        this.dirty = false;
        this.notifications.success(this.intl.t('extended-service-rates.console.editor.created', { name: created.name }));

        return this.hostRouter.transitionTo(route('profiles.details.index'), created.key);
    }

    @action cancel() {
        return this.hostRouter.transitionTo(route('profiles.index'));
    }
}
