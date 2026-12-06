import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { action } from '@ember/object';
import { inject as service } from '@ember/service';
import { refusalText } from '../../utils/rating-text';

// Renames a profile in place. Only the name changes: the code is how URLs and loaders find the
// profile, so it stays, and no version is saved.
export default class RatingProfileRenameComponent extends Component {
    @service intl;
    @tracked open = false;
    @tracked name = '';
    @tracked failure = null;
    @tracked saving = false;

    get cannotSave() {
        return this.saving || this.name.trim() === '';
    }

    get failureText() {
        return this.failure ? refusalText(this.intl, this.failure) : null;
    }

    @action begin() {
        this.name = this.args.name ?? '';
        this.failure = null;
        this.open = true;
    }

    @action type(event) {
        this.name = event.target.value;
    }

    @action cancel() {
        this.open = false;
    }

    @action async save() {
        this.saving = true;
        this.failure = null;
        try {
            await this.args.onSave(this.name.trim());
            this.open = false;
        } catch (refusal) {
            this.failure = refusal;
        } finally {
            this.saving = false;
        }
    }
}
