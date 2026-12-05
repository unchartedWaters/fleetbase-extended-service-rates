import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { action } from '@ember/object';
import { inject as service } from '@ember/service';
import { refusalText } from '../../utils/rating-text';

// Finds a Fleet-Ops customer by name and puts it on the profile. Customers get a record, and so
// their own values and rate lists, only once added here; until then they use the company default.
export default class RatingCustomerAddComponent extends Component {
    @service intl;
    @tracked text = '';
    @tracked found = null;
    @tracked failure = null;
    @tracked busy = false;

    get searched() {
        return this.found !== null;
    }

    get results() {
        return (this.found ?? []).map((customer) => ({
            ...customer,
            here: customer.where === 'here',
            note: this.intl.t(
                {
                    here: 'extended-service-rates.console.customer-add.here',
                    default: 'extended-service-rates.console.customer-add.on-default',
                    other: 'extended-service-rates.console.customer-add.on-profile',
                }[customer.where],
                { profile: customer.profile }
            ),
            label: this.intl.t(`extended-service-rates.console.customer-add.${customer.where === 'other' ? 'move' : 'add'}`),
        }));
    }

    get failureText() {
        return this.failure ? refusalText(this.intl, this.failure) : null;
    }

    @action type(event) {
        this.text = event.target.value;
    }

    @action key(event) {
        if (event.key === 'Enter') {
            event.preventDefault();
            this.find();
        }
    }

    @action async find() {
        this.failure = null;
        try {
            this.found = (await this.args.onSearch(this.text.trim())).customers;
        } catch (refusal) {
            this.failure = refusal;
        }
    }

    @action async add(uuid) {
        this.failure = null;
        this.busy = true;
        try {
            await this.args.onAdd(uuid);
        } catch (refusal) {
            this.failure = refusal;
        } finally {
            this.busy = false;
        }
    }
}
