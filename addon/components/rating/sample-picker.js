import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { action } from '@ember/object';

// Starts a new profile blank or from a sample. A sample only fills the editor: nothing is saved
// until the profile is created.
export default class RatingSamplePickerComponent extends Component {
    @tracked chosen = '';

    get sample() {
        return (this.args.samples ?? []).find((sample) => sample.key === this.chosen) ?? null;
    }

    @action pick(event) {
        this.chosen = event.target.value;
        this.args.onPick(this.sample);
    }
}
