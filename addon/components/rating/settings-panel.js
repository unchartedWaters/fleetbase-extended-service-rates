import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { action } from '@ember/object';

// Which profile prices every order, and whether orders are priced automatically. Automatic rating
// needs a default profile, so the toggle stays off until one is chosen.
export default class RatingSettingsPanelComponent extends Component {
    @tracked defaultProfile = this.args.settings?.default_profile ?? '';
    @tracked enabled = Boolean(this.args.settings?.order_rating_enabled && this.args.settings?.default_profile);
    @tracked saving = false;
    @tracked refusal = null;
    @tracked confirming = false;

    get profiles() {
        return this.args.settings?.profiles ?? [];
    }

    get noProfile() {
        return this.defaultProfile === '';
    }

    // What this save would change for every order, so it is confirmed first: the default is cleared
    // or switched, or automatic pricing is turned off. Setting a first default asks nothing.
    get confirmNotes() {
        const was = this.args.settings?.default_profile ?? '';
        const wasEnabled = Boolean(this.args.settings?.order_rating_enabled && was);
        if (was !== '' && this.noProfile) {
            return [{ key: 'cleared' }];
        }
        const notes = [];
        if (was !== '' && this.defaultProfile !== was) {
            notes.push({ key: 'switched', name: this.profiles.find((profile) => profile.key === this.defaultProfile)?.name ?? this.defaultProfile });
        }
        if (wasEnabled && !this.enabled) {
            notes.push({ key: 'off' });
        }

        return notes;
    }

    @action chooseProfile(event) {
        this.defaultProfile = event.target.value;
        this.confirming = false;
        if (this.noProfile) {
            this.enabled = false;
        }
    }

    @action toggleEnabled(event) {
        this.enabled = event.target.checked;
        this.confirming = false;
    }

    @action cancelConfirm() {
        this.confirming = false;
    }

    @action save() {
        if (this.confirmNotes.length > 0 && !this.confirming) {
            this.confirming = true;

            return;
        }

        return this.send();
    }

    async send() {
        this.confirming = false;
        this.saving = true;
        this.refusal = null;
        try {
            await this.args.onSave?.({ default_profile: this.noProfile ? null : this.defaultProfile, order_rating_enabled: this.enabled });
        } catch (refusal) {
            this.refusal = refusal;
        } finally {
            this.saving = false;
        }
    }
}
