import { tracked } from '@glimmer/tracking';
import { action } from '@ember/object';

/**
 * What the admin's organization pages share: what a status means, how codes are written, and the
 * fields an admin can edit.
 */

/** An organization's statuses. The API stores "active" as none at all. */
export const STATUSES = [
    { value: 'active', label: 'Active', icon: 'circle-check', tone: 'good' },
    { value: 'inactive', label: 'Inactive', icon: 'circle-pause', tone: 'neutral' },
    { value: 'suspended', label: 'Suspended', icon: 'ban', tone: 'critical' },
];

/** Why an organization is listed as needing attention (backend OrganizationSummary::reasons). */
export const ATTENTION_REASONS = {
    missing_owner: { label: 'No owner', tone: 'serious' },
    status: { label: 'Not active', tone: 'critical' },
    trial_ended: { label: 'Trial ended', tone: 'critical' },
    trial_ending: { label: 'Trial ending', tone: 'warning' },
    onboarding: { label: 'Onboarding incomplete', tone: 'warning' },
};

/**
 * "Active" for "active", "Past due" for "past_due".
 */
export function humanizeStatus(status) {
    const known = STATUSES.find(({ value }) => value === (status || 'active'));
    if (known) {
        return known.label;
    }

    const words = String(status).replace(/[_-]+/g, ' ').trim();

    return words.charAt(0).toUpperCase() + words.slice(1);
}

/**
 * The colour of a status, one of the tones in app/styles/dashboard-statistics.css.
 */
export function statusTone(status) {
    return STATUSES.find(({ value }) => value === (status || 'active'))?.tone ?? 'warning';
}

/**
 * "Singapore" for "SG"; the code itself when the name is not known.
 */
export function countryName(code) {
    if (!code) {
        return null;
    }

    try {
        return new Intl.DisplayNames(undefined, { type: 'region' }).of(code.toUpperCase()) ?? code;
    } catch {
        return code;
    }
}

/**
 * A day from a record's date or the API's text, as "Y-m-d". The API writes both in UTC.
 */
export function dayOf(value) {
    if (!value) {
        return '';
    }

    const date = value instanceof Date ? value : new Date(value);

    return Number.isNaN(date.getTime()) ? '' : date.toISOString().slice(0, 10);
}

/**
 * The query string of a list without the parameters that are not set: URLSearchParams would send
 * them as "undefined" and "null".
 */
export function listQuery(params) {
    return Object.fromEntries(Object.entries(params).filter(([, value]) => value !== undefined && value !== null && value !== ''));
}

const FIELDS = ['name', 'description', 'type', 'phone', 'website_url', 'country', 'timezone', 'currency', 'plan', 'trial_ends_at'];

/**
 * An organization's details while an admin edits them. The record itself is left alone until the
 * API has accepted the changes.
 */
export class OrganizationDraft {
    @tracked name = '';
    @tracked description = '';
    @tracked type = '';
    @tracked phone = '';
    @tracked website_url = '';
    @tracked country = '';
    @tracked timezone = '';
    @tracked currency = '';
    @tracked plan = '';
    @tracked trial_ends_at = '';

    constructor(organization = {}) {
        this.original = Object.fromEntries(FIELDS.map((field) => [field, field === 'trial_ends_at' ? dayOf(organization[field]) : (organization[field] ?? '')]));
        Object.assign(this, this.original);
    }

    @action set(field, value) {
        this[field] = value ?? '';
    }

    @action input(field, event) {
        this.set(field, event.target.value);
    }

    get isValid() {
        return this.valueOf('name') !== null;
    }

    valueOf(field) {
        const value = typeof this[field] === 'string' ? this[field].trim() : this[field];

        return value === '' || value === undefined ? null : value;
    }

    /**
     * What was edited, as the API takes it: emptied fields are null.
     */
    get changes() {
        return Object.fromEntries(FIELDS.filter((field) => (this.valueOf(field) ?? '') !== this.original[field]).map((field) => [field, this.valueOf(field)]));
    }

    /**
     * Every field that has a value.
     */
    get values() {
        return Object.fromEntries(FIELDS.map((field) => [field, this.valueOf(field)]).filter(([, value]) => value !== null));
    }
}

/**
 * Someone being added to an organization: an account that exists, or a new one.
 */
export class MemberForm {
    @tracked mode = 'existing';
    @tracked person = null;
    @tracked name = '';
    @tracked email = '';
    @tracked phone = '';
    @tracked role = null;
    @tracked invite = false;
    @tracked owner = false;

    constructor(values = {}) {
        Object.assign(this, values);
    }

    @action set(field, value) {
        this[field] = value;
    }

    get isNew() {
        return this.mode === 'new';
    }

    /**
     * An account that exists can be asked rather than added; an owner has to be a member already.
     */
    get canInvite() {
        return !this.isNew && !this.owner;
    }

    /**
     * What has to be filled in first, or null.
     */
    get problem() {
        if (this.isNew && (!this.name.trim() || !this.email.trim())) {
            return "Enter the person's name and email.";
        }

        if (!this.isNew && !this.person) {
            return 'Select a person.';
        }

        return this.role ? null : 'Select a role.';
    }

    get payload() {
        const person = this.isNew ? { name: this.name.trim(), email: this.email.trim(), phone: this.phone || null } : { user: this.person.uuid };

        return { ...person, role: this.role, owner: this.owner, invite: this.canInvite && this.invite };
    }
}
