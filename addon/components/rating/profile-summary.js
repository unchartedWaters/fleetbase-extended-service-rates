import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { action } from '@ember/object';
import { inject as service } from '@ember/service';
import { kindOf, variantOf } from '../../utils/profile-form';

// A saved profile at a glance: what each section holds, by name. Every field is behind one
// click, drawn by the block.
export default class RatingProfileSummaryComponent extends Component {
    @service intl;
    @tracked all = false;

    get sections() {
        return (this.args.form?.sections ?? [])
            .filter((section) => section.list || section.map)
            .map((section) => {
                const held = this.args.definition?.[section.key];
                const items = section.list ? (held ?? []) : Object.keys(held ?? {}).map((name) => ({ name }));
                const kind = kindOf(this.args.form, section.kind);

                return {
                    key: section.key,
                    count: items.length,
                    items: items.map((item, index) => {
                        const variant = variantOf(kind, item);
                        const variantKey = `extended-service-rates.console.variant.${variant}`;

                        return {
                            id: `${section.key}.${index}`,
                            name: item.name || item.code || item.key || String(index + 1),
                            variant: variant && this.intl.exists(variantKey) ? this.intl.t(variantKey) : null,
                            off: item.enabled === false,
                        };
                    }),
                };
            });
    }

    @action toggle() {
        this.all = !this.all;
    }
}
