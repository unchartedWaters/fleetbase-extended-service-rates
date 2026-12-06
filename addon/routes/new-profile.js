import Route from '@ember/routing/route';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { confirmLeaving } from '../utils/unsaved';
import { newItem } from '../utils/profile-form';

export default class NewProfileRoute extends Route {
    @service ratingApi;
    @service intl;

    // from is the key of a profile to copy: its definition is the starting point, under a new name and code.
    queryParams = { from: { refreshModel: true } };

    async model({ from } = {}) {
        const [form, source, samples] = await Promise.all([
            this.ratingApi.form(),
            from ? this.ratingApi.get(`admin/profiles/${this.ratingApi.segment(from)}`) : null,
            // A copy starts from its source, so it offers no samples.
            from ? { samples: [] } : this.ratingApi.get('admin/samples'),
        ]);
        if (source) {
            return { form, samples: [], definition: source.version.definition, startName: this.intl.t('extended-service-rates.console.profile.copy-name', { name: source.name }) };
        }
        // km is the default for a new profile only; a saved profile keeps the unit it was made with.
        const definition = { ...newItem(form, 'profile'), distance_unit: 'km' };
        for (const section of form.sections) {
            if (section.list) {
                definition[section.key] = [];
            } else if (section.map) {
                definition[section.key] = {};
            }
        }

        return { form, definition, samples: samples.samples };
    }

    @action willTransition(transition) {
        confirmLeaving(this.controller, transition, this.intl);
    }
}
