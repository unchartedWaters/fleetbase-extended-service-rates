import Component from '@glimmer/component';
import { action } from '@ember/object';
import { inject as service } from '@ember/service';
import { kindOf, keyFrom, problemsAt, helpFor, variantNames, variantOf, fieldsFor, settle, switchVariant, unknownFields, withoutKey } from '../../utils/profile-form';

// The fields of one profile element (or nested object) of a kind, with its variant chooser and
// any fields the format doesn't know, kept and removable. @context is the top element, which
// column and choice references are resolved against. @ignore names fields shown elsewhere (the
// profile's own sections, beside its general fields).
// Optional extras of a top-level item, kept under "Advanced" so the usual fields come first.
const ADVANCED = ['description', 'code', 'minimum', 'maximum', 'effective_from', 'effective_until', 'enabled', 'if_missing', 'requires', 'skipped_for', 'offered'];

export default class RatingFieldsComponent extends Component {
    @service intl;

    get kind() {
        return kindOf(this.args.env.form, this.args.kind);
    }

    get value() {
        return this.args.value ?? {};
    }

    get context() {
        return this.args.context ?? this.value;
    }

    get variants() {
        return variantNames(this.kind);
    }

    get variantHelp() {
        return helpFor(this.intl, this.args.kind, this.kind.discriminator ?? 'variant');
    }

    get variant() {
        return variantOf(this.kind, this.value);
    }

    get entries() {
        const list = fieldsFor(this.kind, this.value).map((field) => ({
            field,
            path: this.pathOf(field.name),
            locked: field.name === 'key' ? this.args.lockKey : undefined,
            advanced: Boolean(this.args.advanced) && field.optional === true && ADVANCED.includes(field.name),
        }));
        // The name comes before the code, which is suggested from it.
        const key = list.findIndex((entry) => entry.field.name === 'key');
        const name = list.findIndex((entry) => entry.field.name === 'name');
        if (key >= 0 && name > key) {
            list.splice(key, 0, ...list.splice(name, 1));
        }

        return list;
    }

    get fields() {
        return this.entries.filter((entry) => !entry.advanced);
    }

    get advancedFields() {
        return this.entries.filter((entry) => entry.advanced);
    }

    // Advanced opens when an extra has a value other than its default, or a problem.
    get advancedOpen() {
        return this.advancedFields.some(({ field, path }) => {
            const value = this.value[field.name];
            const set = value !== undefined && value !== null && value !== '' && !(Array.isArray(value) && value.length === 0) && value !== field.default;

            return set || problemsAt(this.args.env.problems, path).length > 0;
        });
    }

    get unknown() {
        const ignored = this.args.ignore ?? [];

        return unknownFields(this.kind, this.value)
            .filter((name) => !ignored.includes(name))
            .map((name) => ({ name, path: this.pathOf(name), value: this.value[name] }));
    }

    pathOf(name) {
        return this.args.path ? `${this.args.path}.${name}` : name;
    }

    @action setField(name, next) {
        const value = { ...this.value, [name]: next };
        // A new item's code follows its name until someone types a code of their own.
        if (name === 'name' && this.args.lockKey === false && this.entries.some((entry) => entry.field.name === 'key')) {
            const key = this.value.key ?? '';
            if (key === '' || key === keyFrom(this.value.name)) {
                value.key = keyFrom(next);
            }
        }
        this.args.onChange(settle(this.kind, value));
    }

    @action setVariant(event) {
        this.args.onChange(switchVariant(this.args.env.form, this.kind, this.value, event.target.value));
    }

    @action removeUnknown(name) {
        this.args.onChange(withoutKey(this.value, name));
    }
}
