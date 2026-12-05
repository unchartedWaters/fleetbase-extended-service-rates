import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { action } from '@ember/object';
import { inject as service } from '@ember/service';
import { formatMoney, formatValue } from '../../utils/money';

// One customer of a profile. Overrides are read-only (they change only through a loader); each is
// shown in its unit next to the profile's own value and the dated change in effect. Each rate list's
// rows are shown with money columns in the profile's currency, and edited in a grid per rate structure.
export default class RatingCustomerDetailsComponent extends Component {
    @service ratingApi;

    @tracked newRateList = '';
    @tracked rateListProblems = [];
    @tracked rateListRefusal = null;

    get tables() {
        return this.args.customer?.profile?.tables ?? [];
    }

    // A rate list is made by saving its first table with no rows; the grids then fill it.
    @action async addRateList() {
        const label = this.newRateList.trim();
        if (label === '' || this.tables.length === 0) {
            return;
        }
        this.rateListProblems = [];
        this.rateListRefusal = null;
        try {
            await this.ratingApi.put(`admin/rate-lists/${this.ratingApi.segment(this.args.customer.uuid)}/rows`, {
                rate_list: label,
                table: this.tables[0].key,
                rows: [],
                replace: true,
            });
            this.newRateList = '';
            await this.args.onChanged?.();
        } catch (refusal) {
            this.rateListProblems = refusal.problems ?? [];
            this.rateListRefusal = refusal.problems?.length ? null : refusal;
        }
    }

    @action typeRateList(event) {
        this.newRateList = event.target.value;
    }

    get currency() {
        return this.args.customer?.profile?.currency;
    }

    get overrides() {
        return (this.args.customer?.overrides ?? []).map((override) => ({
            path: override.path,
            // the code path in words; the path itself stays as the tooltip
            name: override.path.replaceAll('_', ' ').split('.').join(' › '),
            value: formatValue(override.path, override.value, this.currency),
            default: override.default === null || override.default === undefined ? null : formatValue(override.path, override.default, this.currency),
            change: override.change ? { value: formatValue(override.path, override.change.value, this.currency), from: override.change.effective_from } : null,
        }));
    }

    get rateLists() {
        const columns = this.args.customer?.profile?.columns ?? {};
        const names = Object.fromEntries(this.tables.flatMap((table) => table.columns.filter((column) => column.name).map((column) => [`${table.key}.${column.key}`, column.name])));

        return (this.args.customer?.rate_lists ?? []).map((rateList) => ({
            ...rateList,
            rows: rateList.rows.map((row) => ({
                ...row,
                key: row.key_values.join(' · '),
                cells: Object.entries(row.values ?? {}).map(([column, value]) => ({
                    column,
                    name: names[`${row.table_key}.${column}`] ?? column,
                    value: columns[row.table_key]?.[column] === 'money' && Number.isInteger(value) ? formatMoney(value, this.currency) : value === null ? '' : String(value),
                })),
            })),
        }));
    }
}
