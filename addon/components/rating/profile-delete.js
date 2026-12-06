import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { action } from '@ember/object';
import { inject as service } from '@ember/service';
import { refusalText } from '../../utils/rating-text';

// Deletes a profile after a confirmation. It is only archived on the server, so its versions are
// kept and it can be restored; the default profile and one with customers are refused.
export default class RatingProfileDeleteComponent extends Component {
    @service intl;
    @tracked asking = false;
    @tracked failure = null;
    @tracked busy = false;

    get failureText() {
        return this.failure ? refusalText(this.intl, this.failure) : null;
    }

    @action ask() {
        this.failure = null;
        this.asking = true;
    }

    @action cancel() {
        this.asking = false;
    }

    @action async confirm() {
        this.busy = true;
        this.failure = null;
        try {
            await this.args.onDelete();
        } catch (refusal) {
            this.failure = refusal;
        } finally {
            this.busy = false;
        }
    }
}
