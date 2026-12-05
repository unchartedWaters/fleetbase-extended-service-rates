import Component from '@glimmer/component';

// Where setup stands, worked out from what exists: nothing is stored, and it disappears when done.
export default class RatingSetupChecklistComponent extends Component {
    get steps() {
        const hasProfile = (this.args.profiles?.length ?? 0) > 0;
        const hasDefault = Boolean(this.args.settings?.default_profile);

        return [
            { id: 'profile', done: hasProfile },
            { id: 'default', done: hasDefault },
            { id: 'pricing', done: hasDefault && Boolean(this.args.settings?.order_rating_enabled) },
        ];
    }

    get complete() {
        return this.steps.every((step) => step.done);
    }
}
