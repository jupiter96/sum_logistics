import Service, { inject as service } from '@ember/service';
import { MemberForm, OrganizationDraft } from '@summit_logistics/console/utils/organization-admin';

const STATUS_PROMPTS = {
    active: {
        title: 'Activate Organization',
        body: (name) => `Activate ${name}? Its members and API keys can use the platform again.`,
        button: 'Activate',
        icon: 'circle-check',
        scheme: 'primary',
        done: 'activated',
    },
    inactive: {
        title: 'Mark as Inactive',
        body: (name) => `Mark ${name} as inactive? This is only a label: members keep their access.`,
        button: 'Mark as Inactive',
        icon: 'circle-pause',
        scheme: 'primary',
        done: 'marked as inactive',
    },
    suspended: {
        title: 'Suspend Organization',
        body: (name) => `Suspend ${name}? Members can no longer use the console and API keys stop working until it is activated again.`,
        button: 'Suspend',
        icon: 'ban',
        scheme: 'danger',
        done: 'suspended',
    },
};

const BULK_STATUS_ACTIONS = { active: 'activate', inactive: 'deactivate', suspended: 'suspend' };

/**
 * What an admin can do to an organization, from the list, its own pages or the archive: each
 * asks first, calls the API and reports the outcome. `onDone` runs once it has worked; without
 * one the current page is reloaded.
 */
export default class OrganizationActionsService extends Service {
    @service fetch;
    @service router;
    @service modalsManager;
    @service notifications;
    @service organizationTotals;

    edit(organization, onDone) {
        const draft = new OrganizationDraft(organization);

        return this.modalsManager.show('modals/organization-details', {
            title: 'Edit Organization',
            acceptButtonText: 'Save Changes',
            acceptButtonIcon: 'save',
            // Stays open when the API refuses a value, so that nothing typed is lost.
            keepOpen: true,
            draft,
            confirm: (modal, close) => {
                if (!draft.isValid) {
                    return this.notifications.warning('An organization needs a name.');
                }

                const changes = draft.changes;
                if (!Object.keys(changes).length) {
                    return close();
                }

                return this.run(modal, close, async () => {
                    await this.fetch.patch(`admin/organizations/${organization.public_id}`, changes);
                    this.notifications.success('Organization updated.');
                    await this.finish(onDone);
                });
            },
        });
    }

    setStatus(organization, status, onDone) {
        const prompt = STATUS_PROMPTS[status];

        return this.confirm(prompt, prompt.body(organization.name), async () => {
            await this.fetch.patch(`companies/${organization.uuid}/status`, { status });
            this.notifications.success(`${organization.name} was ${prompt.done}.`);
            await this.finish(onDone);
        });
    }

    archive(organization, onDone) {
        return this.askToArchive({ title: 'Archive Organization', subject: organization.name, phrase: organization.name }, async (reason) => {
            await this.fetch.delete(`admin/organizations/${organization.public_id}`, { reason });
            this.notifications.success(`${organization.name} was archived.`);
            await this.finish(onDone);
        });
    }

    restore(organization, onDone) {
        const prompt = { title: 'Restore Organization', button: 'Restore', icon: 'rotate-left', scheme: 'primary' };

        return this.confirm(prompt, `Restore ${organization.name}? Its members, API keys and records come back as they were.`, async () => {
            await this.fetch.post(`admin/organizations/${organization.public_id}/restore`);
            this.notifications.success(`${organization.name} was restored.`);
            await this.finish(onDone);
        });
    }

    /**
     * One status for several organizations.
     */
    setStatuses(organizations, status, onDone) {
        const prompt = STATUS_PROMPTS[status];

        return this.confirm(prompt, prompt.body(this.describe(organizations)), () => this.bulk(BULK_STATUS_ACTIONS[status], organizations, prompt.done, {}, onDone));
    }

    archiveAll(organizations, onDone) {
        return this.askToArchive({ title: 'Archive Organizations', subject: this.describe(organizations), phrase: 'ARCHIVE' }, (reason) =>
            this.bulk('archive', organizations, 'archived', { reason }, onDone)
        );
    }

    /**
     * @param {object} values what the form starts with
     */
    addMember(organization, values, onDone) {
        const form = new MemberForm(values);

        return this.modalsManager.show('modals/organization-member', {
            title: `Add to ${organization.name}`,
            acceptButtonText: 'Add',
            acceptButtonIcon: 'user-plus',
            keepOpen: true,
            organization,
            form,
            confirm: (modal, close) => {
                if (form.problem) {
                    return this.notifications.warning(form.problem);
                }

                return this.run(modal, close, async () => {
                    this.announceMember(await this.fetch.post(`admin/organizations/${organization.public_id}/members`, form.payload));
                    await this.finish(onDone);
                });
            },
        });
    }

    announceMember({ user, joined, invited, invitation_sent: sent }) {
        const name = user.name || user.email;

        if (invited && !sent) {
            return this.notifications.warning(`${joined ? `${name} was added` : `${name} was invited`}, but the invitation could not be emailed. Send it again from the Invitations tab.`);
        }

        if (!joined) {
            return this.notifications.success(`${name} was invited.`);
        }

        this.notifications.success(invited ? `${name} was added, and emailed an invitation to choose a password.` : `${name} was added.`);
    }

    changeRole(organization, user, onDone) {
        const name = user.name || user.email;

        return this.modalsManager.show('modals/organization-member-role', {
            title: 'Change Role',
            acceptButtonText: 'Change Role',
            acceptButtonIcon: 'user-shield',
            keepOpen: true,
            organization,
            person: name,
            role: user.membership?.role_id,
            selectRole: (role) => this.modalsManager.setOption('role', role),
            confirm: (modal, close) => {
                const role = modal.getOption('role');
                if (!role) {
                    return this.notifications.warning('Select a role.');
                }

                return this.run(modal, close, async () => {
                    await this.fetch.patch(`admin/organizations/${organization.public_id}/members/${user.uuid ?? user.id}`, { role });
                    this.notifications.success(`The role of ${name} was changed.`);
                    await this.finish(onDone);
                });
            },
        });
    }

    async bulk(name, organizations, outcome, params, onDone) {
        const { done, failed } = await this.fetch.post('admin/organizations/bulk', {
            action: name,
            organizations: organizations.map((organization) => organization.public_id),
            ...params,
        });

        if (done > 0) {
            this.notifications.success(`${done} ${done === 1 ? 'organization was' : 'organizations were'} ${outcome}.`);
        }
        if (failed?.length) {
            this.notifications.warning(failed.map((failure) => `${failure.name ?? failure.id}: ${failure.error}`).join(' '));
        }

        await this.finish(onDone);
    }

    /**
     * "Acme", "Acme and Beta" or "Acme, Beta and 3 more".
     */
    describe(organizations) {
        const names = organizations.map((organization) => organization.name);

        if (names.length < 3) {
            return names.join(' and ');
        }

        return `${names[0]}, ${names[1]} and ${names.length - 2} more`;
    }

    confirm(prompt, body, work) {
        return this.modalsManager.confirm({
            title: prompt.title,
            body,
            acceptButtonText: prompt.button,
            acceptButtonIcon: prompt.icon,
            acceptButtonScheme: prompt.scheme,
            keepOpen: true,
            confirm: (modal, close) => this.run(modal, close, work),
        });
    }

    askToArchive({ title, subject, phrase }, work) {
        return this.modalsManager.show('modals/archive-organization', {
            title,
            acceptButtonText: 'Archive',
            acceptButtonIcon: 'box-archive',
            acceptButtonScheme: 'danger',
            // Until the phrase has been typed (components/modals/archive-organization).
            acceptButtonDisabled: true,
            keepOpen: true,
            subject,
            phrase,
            reason: '',
            confirm: (modal, close) => this.run(modal, close, () => work(modal.getOption('reason')?.trim() || null)),
        });
    }

    /**
     * Does the work behind a dialog's button. The dialog closes once it has worked, and stays for
     * another try when it has not.
     */
    async run(modal, close, work) {
        modal.startLoading();

        try {
            await work();
            await close();
        } catch (error) {
            modal.stopLoading();
            this.notifications.serverError(error);
        }
    }

    /**
     * Brings the tab counts and the page up to date.
     */
    async finish(onDone) {
        this.organizationTotals.load();

        await (typeof onDone === 'function' ? onDone() : this.router.refresh());
    }
}
