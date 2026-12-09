import { module, test } from 'qunit';
import { countryName, dayOf, humanizeStatus, listQuery, MemberForm, OrganizationDraft, statusTone } from '@summit_logistics/console/utils/organization-admin';

module('Unit | Utility | organization-admin', function () {
    test('a status has a name and a colour, and none at all is active', function (assert) {
        assert.deepEqual([null, '', 'active', 'inactive', 'suspended', 'past_due'].map(humanizeStatus), ['Active', 'Active', 'Active', 'Inactive', 'Suspended', 'Past due']);
        assert.deepEqual([null, 'active', 'inactive', 'suspended', 'past_due'].map(statusTone), ['good', 'good', 'neutral', 'critical', 'warning']);
    });

    test('a country without a known name keeps its code', function (assert) {
        assert.strictEqual(countryName(null), null);
        assert.ok(countryName('sg').length >= 2);
        assert.strictEqual(countryName('not a code'), 'not a code');
    });

    test('dayOf reads the day of a record date or of the API', function (assert) {
        assert.strictEqual(dayOf(new Date('2027-01-31T23:59:59Z')), '2027-01-31');
        assert.strictEqual(dayOf('2027-01-31T23:59:59.000000Z'), '2027-01-31');
        assert.deepEqual([null, undefined, '', 'never'].map(dayOf), ['', '', '', '']);
    });

    test('listQuery leaves out what is not set', function (assert) {
        assert.deepEqual(listQuery({ page: 1, query: '', status: undefined, role: null, done: false, count: 0 }), { page: 1, done: false, count: 0 });
    });
});

module('Unit | Utility | organization-admin | OrganizationDraft', function () {
    const ACME = { name: 'Acme', description: null, country: 'SG', trial_ends_at: new Date('2027-01-31T23:59:59Z'), status: 'active' };

    test('nothing has changed until something is edited', function (assert) {
        const draft = new OrganizationDraft(ACME);

        assert.deepEqual(draft.changes, {});
        assert.strictEqual(draft.trial_ends_at, '2027-01-31');
        assert.strictEqual(draft.description, '');

        draft.name = '  Acme ';
        assert.deepEqual(draft.changes, {}, 'spaces around a value are not a change');
    });

    test('only what was edited is sent, and what was emptied as null', function (assert) {
        const draft = new OrganizationDraft(ACME);

        draft.set('country', null);
        draft.input('description', { target: { value: 'Movers' } });
        draft.trial_ends_at = '';

        assert.deepEqual(draft.changes, { description: 'Movers', country: null, trial_ends_at: null });
        assert.strictEqual(ACME.country, 'SG', 'the record is left alone');
    });

    test('a new organization sends the fields that have a value', function (assert) {
        const draft = new OrganizationDraft({ timezone: 'Asia/Singapore' });
        assert.false(draft.isValid, 'it needs a name');

        draft.name = ' ';
        assert.false(draft.isValid);

        draft.name = 'Acme ';
        assert.true(draft.isValid);
        assert.deepEqual(draft.values, { name: 'Acme', timezone: 'Asia/Singapore' });
    });
});

module('Unit | Utility | organization-admin | MemberForm', function () {
    test('someone with an account is added or invited', function (assert) {
        const form = new MemberForm({ invite: true });
        assert.strictEqual(form.problem, 'Select a person.');

        form.set('person', { uuid: 'user_1' });
        assert.strictEqual(form.problem, 'Select a role.');

        form.set('role', 'role_1');
        assert.strictEqual(form.problem, null);
        assert.deepEqual(form.payload, { user: 'user_1', role: 'role_1', owner: false, invite: true });

        form.set('owner', true);
        assert.false(form.canInvite, 'an owner joins at once');
        assert.deepEqual(form.payload, { user: 'user_1', role: 'role_1', owner: true, invite: false });
    });

    test('someone new needs a name and an email', function (assert) {
        const form = new MemberForm({ mode: 'new', name: ' Ana ', role: 'role_1', invite: true });
        assert.strictEqual(form.problem, "Enter the person's name and email.");

        form.set('email', ' ana@acme.test ');
        assert.strictEqual(form.problem, null);
        assert.deepEqual(form.payload, { name: 'Ana', email: 'ana@acme.test', phone: null, role: 'role_1', owner: false, invite: false }, 'a new account is always invited');
    });
});
