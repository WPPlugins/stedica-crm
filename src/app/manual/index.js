/**
 * The manuals behind each page's Manual button: what the page is for, what is on it and how
 * to use it. One per screen, plus one for a single record ("contacts:record"). Loaded as its
 * own chunk the first time someone opens a manual.
 *
 * UI labels are wrapped in <b></b>; translations keep the tags.
 */
import { __ } from '@wordpress/i18n';

import data from '../data';

const MANUALS = {
	today: () => ( {
		title: __( 'Today', 'stedica-crm' ),
		intro: __( 'Today is the CRM’s home page: what needs you now, in one place. It opens first in the WordPress admin and in the phone app.', 'stedica-crm' ),
		sections: [
			{
				title: __( 'What is on this page', 'stedica-crm' ),
				items: [
					__( 'While setup is under way and you manage settings, a card with how far along you are and <b>Continue setup</b>. <b>Hide</b> puts it away; the checklist stays under <b>Settings</b>, in the <b>General</b> section.', 'stedica-crm' ),
					__( 'At the top, the day and a greeting, pills for what is due (overdue tasks, tasks due today, deals that need you) and buttons to add a contact, deal, task or company, or to import contacts. Click a pill to open its list.', 'stedica-crm' ),
					__( '<b>Key figures</b>: your open pipeline, what was won in the last 30 days with the win rate, your contacts and companies, your open tasks and newly qualified leads. Click a figure to open its page. The deal and lead figures need access to reports.', 'stedica-crm' ),
					__( '<b>Your tasks</b>, with how many are due: the ones assigned to you that are overdue or due today. Tick a task to mark it done.', 'stedica-crm' ),
					__( '<b>Newly qualified leads</b>, when there are any: contacts who reached a scoring threshold in the last 14 days.', 'stedica-crm' ),
					__( '<b>Deals that need you</b>: your open deals with nothing logged lately, past their close date or with an overdue task.', 'stedica-crm' ),
					__( 'Beside them on wide screens, or below them on narrow ones: <b>Pipeline by stage</b>, the contacts <b>Recently added</b> and, in the WordPress admin, a link to the mobile app.', 'stedica-crm' ),
				],
			},
			{
				title: __( 'Work through your day', 'stedica-crm' ),
				steps: [
					__( 'Start with the overdue tasks. Click a task to open it, or tick it when it is done.', 'stedica-crm' ),
					__( 'Get in touch with the newly qualified leads: they are the people most ready to talk.', 'stedica-crm' ),
					__( 'Open each deal that needs you. Log what happened on its timeline, or move it to the next stage.', 'stedica-crm' ),
					__( 'Use the buttons at the top to add anything new as it comes up.', 'stedica-crm' ),
				],
			},
			{
				title: __( 'Good to know', 'stedica-crm' ),
				items: [
					__( 'Tasks and deals here are yours. The <b>Tasks</b> and <b>Deals</b> pages show everyone’s.', 'stedica-crm' ),
					__( 'Due dates use your site’s time zone. A task due earlier today already counts as overdue.', 'stedica-crm' ),
					__( 'On a phone, Today is the first tab at the bottom of the screen.', 'stedica-crm' ),
					__( 'In the phone app, <b>This device</b> at the top keeps a copy for working without a connection and turns on task reminders for this phone or computer.', 'stedica-crm' ),
				],
			},
		],
		related: [
			{ label: __( 'Tasks', 'stedica-crm' ), path: '/tasks' },
			{ label: __( 'Deals', 'stedica-crm' ), path: '/deals' },
			{ label: __( 'Contacts', 'stedica-crm' ), path: '/contacts' },
		],
	} ),

	contacts: () => ( {
		title: __( 'Contacts', 'stedica-crm' ),
		intro: __( 'Everyone in your CRM: customers, leads, subscribers and partners. Find people, group them, act on many at once, and bring contacts in or take them out as CSV files.', 'stedica-crm' ),
		sections: [
			{
				title: __( 'What is on this page', 'stedica-crm' ),
				items: [
					__( 'The contact list, with search and quick filters by stage, owner, tags and lists.', 'stedica-crm' ),
					__( '<b>Add contact</b>, to enter one person by hand.', 'stedica-crm' ),
					__( 'The segment menu (<b>All contacts</b> by default) and <b>Advanced filter</b>, for detailed searches you can save.', 'stedica-crm' ),
					__( '<b>Import</b> and <b>Export</b>, for CSV files.', 'stedica-crm' ),
					__( '<b>Possible duplicates</b>: contacts that may be the same person.', 'stedica-crm' ),
					__( 'Bulk actions, once you tick contacts in the list.', 'stedica-crm' ),
					__( 'The view options (the cog), to show or hide columns such as Grade, Engagement, Source, Last seen, your custom fields and, with a store, Lifetime value, Orders and RFM segment.', 'stedica-crm' ),
				],
			},
			{
				title: __( 'Find people with the advanced filter', 'stedica-crm' ),
				steps: [
					__( 'Click <b>Advanced filter</b>.', 'stedica-crm' ),
					__( 'Choose whether contacts must match <b>All of these</b> or <b>Any of these</b>.', 'stedica-crm' ),
					__( 'Click <b>Add condition</b>, then pick a field, a comparison and a value. You can use contact and company details, tags, lists, tasks, deals, email campaigns, automations, consent, website activity, scores, store purchases and custom fields.', 'stedica-crm' ),
					__( 'To leave people out, add conditions under <b>But leave out contacts that match</b>. The count updates as you go.', 'stedica-crm' ),
					__( 'Click <b>Apply</b>. To keep the filter, enter a name under <b>Save as a segment named</b> and click <b>Save segment</b>.', 'stedica-crm' ),
				],
			},
			{
				title: __( 'Change a saved segment', 'stedica-crm' ),
				steps: [
					__( 'Choose the segment in the segment menu.', 'stedica-crm' ),
					__( 'Open the ⋮ menu beside it and choose <b>Rename</b>, <b>Change the filter</b> or <b>Delete</b>.', 'stedica-crm' ),
					__( 'After changing the filter, click <b>Update</b> to save it in the segment, or <b>Apply</b> to try it without saving.', 'stedica-crm' ),
				],
			},
			{
				title: __( 'Clean up possible duplicates', 'stedica-crm' ),
				steps: [
					__( 'Click <b>Possible duplicates</b>. Each pair shares a name (whatever the accents, capitals or word order) or a phone number.', 'stedica-crm' ),
					__( 'If they are the same person, click <b>Merge…</b>, choose which contact to <b>Keep</b> and click <b>Merge</b>.', 'stedica-crm' ),
					__( 'If they are two people, click <b>Not the same person</b>. The pair is not shown again.', 'stedica-crm' ),
				],
			},
			{
				title: __( 'Change many contacts at once', 'stedica-crm' ),
				steps: [
					__( 'Tick the contacts you want, or tick the box at the top to select the whole page.', 'stedica-crm' ),
					__( 'Choose an action: <b>Add tag</b>, <b>Remove tag</b>, <b>Add to list</b>, <b>Take off list</b>, <b>Change stage</b>, <b>Change owner</b>, <b>Add to an automation</b>, <b>Delete</b> or <b>Export selected</b>.', 'stedica-crm' ),
					__( 'Choose the tag, list, stage, owner or automation, then click <b>Apply</b>. The message afterwards says how many changed and how many were skipped.', 'stedica-crm' ),
				],
			},
			{
				title: __( 'Good to know', 'stedica-crm' ),
				items: [
					__( 'Each email address belongs to one contact only, so nobody is entered twice.', 'stedica-crm' ),
					__( 'A segment stays up to date: people move in and out as their details change.', 'stedica-crm' ),
					__( 'Whoever saved a segment can rename, change or delete it, and so can CRM Admins and Managers. Deleting a segment keeps its contacts.', 'stedica-crm' ),
					__( 'Each contact is checked for data-quality issues, such as a throwaway email or a phone that is not a number. Find them with the <b>Data quality</b> condition in the advanced filter, or on the <b>Data quality</b> report.', 'stedica-crm' ),
					__( '<b>Add to list</b> asks you to confirm these people agreed to receive messages. Anyone who unsubscribed, withdrew email consent or objected is left off.', 'stedica-crm' ),
					__( 'Exports leave out fields marked sensitive, and every export is recorded in the activity log.', 'stedica-crm' ),
					__( 'Deleting contacts also deletes their notes, tasks and history, and cannot be undone. Only CRM Admins and Managers can delete.', 'stedica-crm' ),
					__( '<b>Add to an automation</b> offers automations that are on and start with <b>Added by hand</b>.', 'stedica-crm' ),
				],
			},
		],
		related: [
			{ label: __( 'Import contacts', 'stedica-crm' ), path: '/import' },
			{ label: __( 'Companies', 'stedica-crm' ), path: '/companies' },
			{ label: __( 'Settings', 'stedica-crm' ), path: '/settings' },
		],
	} ),

	'contacts:record': () => ( {
		title: __( 'Contact page', 'stedica-crm' ),
		intro: __( 'Everything about one person: their details, score, consent, deals, tasks, website visits and the full history of what happened with them.', 'stedica-crm' ),
		sections: [
			{
				title: __( 'What is on this page', 'stedica-crm' ),
				items: [
					__( 'At the top: name, grade, job title, company, tags and a <b>Stage</b> picker. Change the stage right there.', 'stedica-crm' ),
					__( 'Data-quality chips beside the tags, such as <b>No name</b> or <b>Shared mailbox</b>. Point at one to see what it means.', 'stedica-crm' ),
					__( 'A note when this person may be the same as another contact, with <b>Open contact</b>, <b>Merge…</b> and <b>Not the same person</b>.', 'stedica-crm' ),
					__( 'Quick actions: <b>Call</b>, <b>Email</b> and <b>WhatsApp</b> (store phone numbers with the country code), <b>Edit</b>, and the ⋮ menu with <b>Merge a duplicate…</b> and <b>Delete contact</b>.', 'stedica-crm' ),
					__( '<b>Email</b>: the campaigns and emails this person received and clicked, sign-ups waiting for confirmation, and whether the address is on the do-not-email list.', 'stedica-crm' ),
					__( '<b>Score</b>: fit, engagement and grade. <b>Why this score?</b> lists every rule and point behind it.', 'stedica-crm' ),
					__( '<b>Details</b>, <b>Automations</b> (which automations this person is in, with <b>Add to an automation</b>), <b>Consent</b>, <b>Deals</b>, <b>Tasks</b> and <b>Website</b> (pages visited, searches, source and last seen).', 'stedica-crm' ),
					__( '<b>Quotes and invoices</b> for this person. <b>Quote</b> and <b>Invoice</b> start a new one.', 'stedica-crm' ),
					__( '<b>Client portal</b>: whether this person can sign in to your client area, and the files you shared with them.', 'stedica-crm' ),
					__( '<b>Timeline</b>: notes, calls, meetings and emails you log, emails from connected mailboxes, and changes the CRM records on its own.', 'stedica-crm' ),
					...( data.ai ? [ __( '<b>Summary</b>: click <b>Summarise</b> for a short AI summary of this person and their recent history. Check it before you rely on it.', 'stedica-crm' ) ] : [] ),
				],
			},
			{
				title: __( 'Give a client access to the portal', 'stedica-crm' ),
				steps: [
					__( 'Once, before the first client: add the <b>Stedica CRM client portal</b> block to a published page, such as “Client area”. Clients sign in there.', 'stedica-crm' ),
					__( 'On the <b>Client portal</b> card, click <b>Give access…</b>. The contact needs an email address.', 'stedica-crm' ),
					__( 'If no account uses that address, click <b>Make the account and email them</b>: WordPress emails them a link to set their password.', 'stedica-crm' ),
					__( 'If an account already uses it, check that it is really this person’s, then click <b>Yes, give access</b>.', 'stedica-crm' ),
					__( '<b>Copy portal link</b> gives you the address to send them. <b>Remove access</b> takes it away and keeps their account.', 'stedica-crm' ),
				],
			},
			{
				title: __( 'Share a file with a client', 'stedica-crm' ),
				steps: [
					__( 'On the <b>Client portal</b> card, click <b>Share a file</b>.', 'stedica-crm' ),
					__( 'Choose the file, add a note if you like, and click <b>Share</b>.', 'stedica-crm' ),
					__( 'The card shows when they downloaded it. The trash button stops sharing it and deletes it.', 'stedica-crm' ),
				],
			},
			{
				title: __( 'Log a call, meeting, email or note', 'stedica-crm' ),
				steps: [
					__( 'In <b>Timeline</b>, choose <b>Note</b>, <b>Call</b>, <b>Meeting</b> or <b>Email</b>.', 'stedica-crm' ),
					__( 'Write what happened.', 'stedica-crm' ),
					__( 'Click <b>Log it</b>. You can edit or delete entries you logged yourself.', 'stedica-crm' ),
					...( data.ai ? [ __( 'To start from a draft, say what the email should say and click <b>Draft with AI</b>. Read and correct it before you send it.', 'stedica-crm' ) ] : [] ),
				],
			},
			{
				title: __( 'Email this person', 'stedica-crm' ),
				steps: [
					__( 'Click <b>Email</b> at the top. Write a subject and a message, then click <b>Send</b>.', 'stedica-crm' ),
					__( 'It goes from your site’s address through the transactional connection, replies come to you, and the message is kept on the timeline.', 'stedica-crm' ),
					__( 'Prefer your own mail app? Click <b>Use my own email app instead</b>.', 'stedica-crm' ),
				],
			},
			{
				title: __( 'Record a consent change by hand', 'stedica-crm' ),
				steps: [
					__( 'On the <b>Consent</b> card, click <b>Record change</b>.', 'stedica-crm' ),
					__( 'Choose the purpose and what they said: gave consent, withdrew it, or objected (which stops every purpose).', 'stedica-crm' ),
					__( 'Explain how you obtained it, for example “Signed paper form at the trade show, 12 May”, then click <b>Record</b>.', 'stedica-crm' ),
				],
			},
			{
				title: __( 'Merge a duplicate', 'stedica-crm' ),
				steps: [
					__( 'Open the contact you want to keep, then choose <b>Merge a duplicate…</b> in the ⋮ menu.', 'stedica-crm' ),
					__( 'Pick the duplicate and click <b>Merge</b>. This contact keeps its values; empty ones, tags, lists, history, tasks, deals, consent, visits and orders come over, and the duplicate is deleted.', 'stedica-crm' ),
				],
			},
			{
				title: __( 'Good to know', 'stedica-crm' ),
				items: [
					...( data.woocommerce || data.edd ? [ __( 'Buyers also get an <b>Orders</b> card: lifetime value, paid orders, average order, RFM segment, recent orders and saved carts.', 'stedica-crm' ) ] : [] ),
					__( 'On a phone, the sections are grouped in tabs: Timeline, Details, Deals, Tasks and Website.', 'stedica-crm' ),
					__( 'On a phone, <b>Quotes and invoices</b> and <b>Client portal</b> are in the Deals tab.', 'stedica-crm' ),
					__( 'In the client portal, clients see their quotes and invoices (not drafts), download the files you shared, correct their name and phone, choose which emails they get, and ask for a copy of their data or for it to be deleted.', 'stedica-crm' ),
					__( 'If someone else saves this contact while you edit it, the form shows their version with your changes on top. Check it and save again.', 'stedica-crm' ),
					__( 'Emails from or to this person in a mailbox connected under <b>Settings → Mailboxes</b> appear on the timeline by themselves, with replies marked <b>Reply</b>. <b>Show more</b> opens a long email in full.', 'stedica-crm' ),
				],
			},
		],
		related: [
			{ label: __( 'Contacts', 'stedica-crm' ), path: '/contacts' },
			{ label: __( 'Deals', 'stedica-crm' ), path: '/deals' },
			{ label: __( 'Tasks', 'stedica-crm' ), path: '/tasks' },
		],
	} ),

	deals: () => ( {
		title: __( 'Deals', 'stedica-crm' ),
		intro: __( 'Your sales opportunities, stage by stage. See what is open, what it is worth, what to expect and which deals need attention.', 'stedica-crm' ),
		sections: [
			{
				title: __( 'What is on this page', 'stedica-crm' ),
				items: [
					__( '<b>Add deal</b>, <b>Board</b> or <b>List</b>, a pipeline menu when you have more than one and, on the board, <b>Search deals</b> and <b>Everyone</b> or <b>Mine</b> (for people who see all records).', 'stedica-crm' ),
					__( '<b>Deals that need attention</b>: open deals with nothing logged lately, past their close date or with an overdue task.', 'stedica-crm' ),
					__( 'The open value, the <b>weighted forecast</b> (each deal’s value times its stage’s win probability) and the number of open deals.', 'stedica-crm' ),
					__( 'The board: one column per stage, with its deals, count, value and weighted value.', 'stedica-crm' ),
					__( 'The list: every deal in a table, with filters for outcome, stage and owner.', 'stedica-crm' ),
				],
			},
			{
				title: __( 'Add a deal', 'stedica-crm' ),
				steps: [
					__( 'Click <b>Add deal</b>.', 'stedica-crm' ),
					__( 'Enter the deal name, then choose the pipeline, stage, value, expected close date and owner.', 'stedica-crm' ),
					__( 'Pick the contact and company, or create them right here: a new contact whose email is already in the CRM is matched to that person.', 'stedica-crm' ),
					__( 'Click <b>Create deal</b>.', 'stedica-crm' ),
				],
			},
			{
				title: __( 'Move a deal', 'stedica-crm' ),
				items: [
					__( 'Drag its card to another column.', 'stedica-crm' ),
					__( 'Or open the card’s ⋮ menu and choose a stage under <b>Move to</b>, <b>Mark won</b> or <b>Mark lost…</b>. This menu works with the keyboard.', 'stedica-crm' ),
					__( 'On a phone, tap <b>Move</b> on a deal and choose a stage, <b>Won</b> or <b>Lost…</b>.', 'stedica-crm' ),
				],
			},
			{
				title: __( 'Good to know', 'stedica-crm' ),
				items: [
					__( 'Won and lost deals leave the board. Find them in the list, or reopen them from the deal page.', 'stedica-crm' ),
					__( 'To keep a deal off the attention list, log calls, meetings and notes on the deal’s own timeline.', 'stedica-crm' ),
					__( 'Each column shows its first 50 deals; <b>Show … more</b> loads the rest.', 'stedica-crm' ),
					__( 'Pipelines, stages, win probabilities, currency and lost reasons are set in <b>Settings → Pipelines</b>.', 'stedica-crm' ),
				],
			},
		],
		related: [
			{ label: __( 'Reports', 'stedica-crm' ), path: '/reports' },
			{ label: __( 'Settings', 'stedica-crm' ), path: '/settings/pipelines' },
			{ label: __( 'Today', 'stedica-crm' ), path: '/today' },
		],
	} ),

	'deals:record': () => ( {
		title: __( 'Deal page', 'stedica-crm' ),
		intro: __( 'Everything about one deal: where it stands, who is involved, what you are selling, and its tasks and history.', 'stedica-crm' ),
		sections: [
			{
				title: __( 'What is on this page', 'stedica-crm' ),
				items: [
					__( 'At the top: change the stage, mark the deal <b>Won</b> or <b>Lost…</b>, or <b>Reopen</b> a closed one. <b>Edit</b> changes its name, pipeline, value, expected close, owner, company and custom fields.', 'stedica-crm' ),
					__( '<b>Details</b>: pipeline, stage and its probability, value, weighted value, dates, owner and company.', 'stedica-crm' ),
					__( '<b>Contacts</b>: everyone involved, each with a role such as Decision maker or Champion.', 'stedica-crm' ),
					__( '<b>Line items</b>, <b>Tasks</b> and <b>Timeline</b>.', 'stedica-crm' ),
					__( '<b>Quotes and invoices</b> for this deal. <b>Create quote</b> starts a quote with the deal’s line items, contact and company.', 'stedica-crm' ),
					...( data.ai ? [ __( '<b>Summary</b>: click <b>Summarise</b> for a short AI summary of this deal and its recent history. Check it before you rely on it.', 'stedica-crm' ) ] : [] ),
				],
			},
			{
				title: __( 'Price a deal with line items', 'stedica-crm' ),
				steps: [
					__( 'In <b>Line items</b>, use <b>Add a product</b> to pick from your catalogue (or your WooCommerce products), or <b>Custom line</b> for anything else.', 'stedica-crm' ),
					__( 'Set the quantity, price and discount of each line.', 'stedica-crm' ),
					__( 'Click <b>Save line items</b>. From then on, the deal’s value is their total.', 'stedica-crm' ),
				],
			},
			{
				title: __( 'Close a deal', 'stedica-crm' ),
				items: [
					__( '<b>Won</b> closes it at once.', 'stedica-crm' ),
					__( '<b>Lost…</b> asks why. Pick a reason, or choose <b>Something else</b> and type one, then click <b>Mark as lost</b>.', 'stedica-crm' ),
					__( '<b>Reopen</b> puts a closed deal back on the board.', 'stedica-crm' ),
				],
			},
			{
				title: __( 'Good to know', 'stedica-crm' ),
				items: [
					__( 'In <b>Contacts</b>, use <b>Add a contact</b>, <b>Make primary</b> and <b>Take off this deal</b>.', 'stedica-crm' ),
					__( 'Moving a deal to another pipeline puts it in that pipeline’s first stage.', 'stedica-crm' ),
					__( 'Deleting a deal removes its line items and history. Its tasks stay, without the link.', 'stedica-crm' ),
				],
			},
		],
		related: [
			{ label: __( 'Deals', 'stedica-crm' ), path: '/deals' },
			{ label: __( 'Reports', 'stedica-crm' ), path: '/reports' },
		],
	} ),

	companies: () => ( {
		title: __( 'Companies', 'stedica-crm' ),
		intro: __( 'The organisations your contacts work for. Link contacts and deals to a company to see everything about that account in one place.', 'stedica-crm' ),
		sections: [
			{
				title: __( 'What is on this page', 'stedica-crm' ),
				items: [
					__( 'The company list, with search, filters and the columns you choose.', 'stedica-crm' ),
					__( '<b>Add company</b>, to create one.', 'stedica-crm' ),
					__( 'Click a company’s name to open its page.', 'stedica-crm' ),
				],
			},
			{
				title: __( 'Add a company', 'stedica-crm' ),
				steps: [
					__( 'Click <b>Add company</b>.', 'stedica-crm' ),
					__( 'Fill in the name, website (such as example.com), phone, industry, country (a two-letter code such as MX or US), owner and any custom fields.', 'stedica-crm' ),
					__( 'Click <b>Create</b>.', 'stedica-crm' ),
				],
			},
			{
				title: __( 'Good to know', 'stedica-crm' ),
				items: [
					__( 'To link a contact to a company, edit the contact and choose the company under <b>Company</b>. Imports and new deals can create companies too.', 'stedica-crm' ),
					__( 'Company details work in the contacts’ advanced filter and in lead scoring.', 'stedica-crm' ),
				],
			},
		],
		related: [
			{ label: __( 'Contacts', 'stedica-crm' ), path: '/contacts' },
			{ label: __( 'Deals', 'stedica-crm' ), path: '/deals' },
		],
	} ),

	'companies:record': () => ( {
		title: __( 'Company page', 'stedica-crm' ),
		intro: __( 'Everything about one company: its details, the people who work there, its deals, tasks and history.', 'stedica-crm' ),
		sections: [
			{
				title: __( 'What is on this page', 'stedica-crm' ),
				items: [
					__( '<b>Details</b>: website, phone, industry, country, owner and custom fields. <b>Edit</b> changes them.', 'stedica-crm' ),
					__( 'The company’s logo beside its name, taken from its own website, when logos are on.', 'stedica-crm' ),
					__( '<b>Registry</b>: the company’s legal name, number, status and registered address from a public registry, with the date they were checked.', 'stedica-crm' ),
					__( '<b>Contacts</b> at this company. <b>Open in Contacts</b> shows them in the full contact list, where you can filter, tag or export them.', 'stedica-crm' ),
					__( '<b>Deals</b>, <b>Tasks</b> (with <b>Add task</b>) and the <b>Timeline</b>, where you log notes, calls, meetings and emails.', 'stedica-crm' ),
					__( '<b>Quotes and invoices</b> for this company. <b>Quote</b> and <b>Invoice</b> start a new one.', 'stedica-crm' ),
					...( data.ai ? [ __( '<b>Summary</b>: click <b>Summarise</b> for a short AI summary of this company and its recent history. Check it before you rely on it.', 'stedica-crm' ) ] : [] ),
				],
			},
			{
				title: __( 'Look a company up in a registry', 'stedica-crm' ),
				steps: [
					__( 'On the <b>Registry</b> card, click <b>Look up in a registry</b>.', 'stedica-crm' ),
					__( 'Choose the registry, type the company’s name or registered number and click <b>Search</b>. Only what you type is sent to the registry.', 'stedica-crm' ),
					__( 'Click <b>Use this</b> beside the right company. Its details are kept with today’s date; the name you gave the company stays as it is.', 'stedica-crm' ),
					__( '<b>Refresh</b> fetches the details again, and <b>Remove</b> forgets them.', 'stedica-crm' ),
				],
			},
			{
				title: __( 'Good to know', 'stedica-crm' ),
				items: [
					__( 'Logos and each registry are off until a CRM Admin turns them on in <b>Settings → Company data</b>.', 'stedica-crm' ),
					__( 'Deleting a company keeps its contacts; they just no longer have a company.', 'stedica-crm' ),
					__( 'Only CRM Admins and Managers can delete companies.', 'stedica-crm' ),
				],
			},
		],
		related: [
			{ label: __( 'Companies', 'stedica-crm' ), path: '/companies' },
			{ label: __( 'Contacts', 'stedica-crm' ), path: '/contacts' },
		],
	} ),

	documents: () => ( {
		title: __( 'Quotes and invoices', 'stedica-crm' ),
		intro: __( 'The quotes you send and the invoices you bill. Each one has its own page for the client, where they can print it, accept or decline a quote, and see how to pay an invoice.', 'stedica-crm' ),
		sections: [
			{
				title: __( 'What is on this page', 'stedica-crm' ),
				items: [
					__( '<b>Quotes</b> or <b>Invoices</b>, with search, filters and the columns you choose.', 'stedica-crm' ),
					__( '<b>New quote</b> or <b>New invoice</b>, to start one for a contact or company.', 'stedica-crm' ),
					__( 'Click a quote or invoice to open it.', 'stedica-crm' ),
				],
			},
			{
				title: __( 'Send a quote', 'stedica-crm' ),
				steps: [
					__( 'Click <b>New quote</b>, choose the contact or company, and click <b>Create draft</b>. On a deal page, <b>Create quote</b> starts one from the deal’s line items.', 'stedica-crm' ),
					__( 'Add the line items, dates, notes and terms, then click <b>Save</b>. <b>Preview</b> shows it as your client will see it.', 'stedica-crm' ),
					__( 'Click <b>Send…</b>. Leave <b>Email it to the client</b> ticked to email them a link, or untick it to share the link or print it yourself.', 'stedica-crm' ),
					__( 'The client accepts by typing their name, or declines with an optional reason. The answer shows on the quote, the contact and the deal.', 'stedica-crm' ),
				],
			},
			{
				title: __( 'Bill a client', 'stedica-crm' ),
				steps: [
					__( 'Open a sent or accepted quote and click <b>Create invoice</b>, or click <b>New invoice</b>.', 'stedica-crm' ),
					__( 'Check the lines and the due date, then click <b>Issue…</b>. Issuing gives the invoice its number and freezes it.', 'stedica-crm' ),
					__( 'When the money comes in, click <b>Record payment…</b>. The invoice becomes <b>Partly paid</b> or <b>Paid</b>.', 'stedica-crm' ),
				],
			},
			{
				title: __( 'Good to know', 'stedica-crm' ),
				items: [
					__( 'A quote gets its number when it is first sent, and an invoice when it is issued. Numbers never repeat. Set the prefixes, your business details, taxes and payment instructions in <b>Settings → Quotes and invoices</b>.', 'stedica-crm' ),
					__( 'Changing a sent quote takes it back to draft until you send it again. An accepted quote and an issued invoice cannot be changed: duplicate the quote, or void the invoice and issue a new one.', 'stedica-crm' ),
					__( 'Clients print the page or save it as a PDF with their browser. The paper size is set in Settings.', 'stedica-crm' ),
					__( 'Invoices past their due date become <b>Overdue</b>. To be emailed when a client accepts, declines or pays, make an automation with that trigger and a <b>Notify the team</b> step.', 'stedica-crm' ),
					...( data.woocommerce ? [ __( 'With WooCommerce, clients can pay invoices online with your shop’s payment methods. Turn it on in Settings; payments are recorded on the invoice.', 'stedica-crm' ) ] : [] ),
					__( 'Clients with portal access also find their quotes and invoices in the client portal.', 'stedica-crm' ),
				],
			},
		],
		related: [
			{ label: __( 'Deals', 'stedica-crm' ), path: '/deals' },
			{ label: __( 'Reports', 'stedica-crm' ), path: '/reports/documents' },
			{ label: __( 'Settings', 'stedica-crm' ), path: '/settings/documents' },
		],
	} ),

	'documents:record': () => ( {
		title: __( 'Quote or invoice page', 'stedica-crm' ),
		intro: __( 'One quote or invoice: who it is for, its lines and totals, and everything that happened to it. Change it, send it, and record what the client answered or paid.', 'stedica-crm' ),
		sections: [
			{
				title: __( 'What is on this page', 'stedica-crm' ),
				items: [
					__( 'At the top, depending on where it stands: <b>Send…</b>, <b>Issue…</b> or <b>Email…</b>, <b>Record payment…</b>, <b>Create invoice</b>, <b>Preview</b>, <b>Copy link</b>, <b>Duplicate</b>, <b>Void</b> and <b>Delete</b>.', 'stedica-crm' ),
					__( '<b>Details</b>: who it is for, the title, contact, dates, owner, whether prices include tax, and the deal.', 'stedica-crm' ),
					__( '<b>Line items</b> with the totals, <b>Notes and terms</b>, <b>Payments</b> on invoices, and <b>History</b>, which shows when it was sent, first opened by the client, and answered or paid.', 'stedica-crm' ),
				],
			},
			{
				title: __( 'Record a payment', 'stedica-crm' ),
				steps: [
					__( 'Click <b>Record payment…</b>.', 'stedica-crm' ),
					__( 'Enter the amount, the date, the method and a reference if you have one, then click <b>Record payment</b>.', 'stedica-crm' ),
					__( 'To undo a mistake, remove the payment under <b>Payments</b>.', 'stedica-crm' ),
				],
			},
			{
				title: __( 'Good to know', 'stedica-crm' ),
				items: [
					__( 'The name and address are copied from the contact and company. <b>Fill in again from the contact and company</b> brings in their latest details.', 'stedica-crm' ),
					__( 'A sent quote or issued invoice keeps the business details it went out with, even if you change them in Settings later.', 'stedica-crm' ),
					__( 'You can delete a quote unless it was accepted, and an invoice only while it is a draft. An issued invoice with no payments can be voided: it keeps its number and stays on record.', 'stedica-crm' ),
					__( 'If someone else saves this document while you edit it, you are told before anything is overwritten.', 'stedica-crm' ),
				],
			},
		],
		related: [
			{ label: __( 'Quotes and invoices', 'stedica-crm' ), path: '/documents' },
			{ label: __( 'Settings', 'stedica-crm' ), path: '/settings/documents' },
		],
	} ),

	tasks: () => ( {
		title: __( 'Tasks', 'stedica-crm' ),
		intro: __( 'Every follow-up in one list: calls to make, quotes to send, people to check on. Tasks keep anything from slipping.', 'stedica-crm' ),
		sections: [
			{
				title: __( 'What is on this page', 'stedica-crm' ),
				items: [
					__( 'Tasks grouped by when they are due: <b>Overdue</b>, <b>Today</b>, <b>Upcoming</b>, <b>No date</b> and <b>Done</b>.', 'stedica-crm' ),
					__( '<b>Mine</b> or <b>Everyone</b>, to see your tasks or the whole team’s.', 'stedica-crm' ),
					__( '<b>Add task</b>, and a link to the contact, company or deal of each task.', 'stedica-crm' ),
				],
			},
			{
				title: __( 'Add a task', 'stedica-crm' ),
				steps: [
					__( 'Click <b>Add task</b> here, on Today, or on a contact, company or deal page.', 'stedica-crm' ),
					__( 'Enter what to do, when it is due, its priority (Low, Normal or High), who it is assigned to and any notes.', 'stedica-crm' ),
					__( 'Click <b>Add task</b>.', 'stedica-crm' ),
				],
			},
			{
				title: __( 'Good to know', 'stedica-crm' ),
				items: [
					__( 'Tick a task to mark it done, and untick it to reopen it. Click a task to edit it.', 'stedica-crm' ),
					__( 'Completed tasks appear on the timeline of their contact, company or deal.', 'stedica-crm' ),
					__( 'Due dates use your site’s time zone. A task due earlier today already counts as overdue.', 'stedica-crm' ),
					__( 'An overdue task on a deal puts that deal on the attention list.', 'stedica-crm' ),
					__( 'To be reminded on your phone or computer, open the phone app, click <b>This device</b> and tick <b>Remind me of my tasks on this device</b>. An admin turns push reminders on first.', 'stedica-crm' ),
				],
			},
		],
		related: [
			{ label: __( 'Today', 'stedica-crm' ), path: '/today' },
			{ label: __( 'Deals', 'stedica-crm' ), path: '/deals' },
		],
	} ),

	email: () => ( {
		title: __( 'Email', 'stedica-crm' ),
		intro: __( 'Send newsletters and announcements to your lists and segments, see who clicked, and keep the people who opted out off every send.', 'stedica-crm' ),
		sections: [
			{
				title: __( 'What is on this page', 'stedica-crm' ),
				items: [
					__( '<b>Campaigns</b>: drafts, scheduled, sending and sent campaigns, with <b>New campaign</b>.', 'stedica-crm' ),
					__( '<b>Templates</b>: designs you reuse. A new campaign can start from one.', 'stedica-crm' ),
					__( '<b>Send log</b>: every email the CRM sent or tried to send, with its status and why one did not go.', 'stedica-crm' ),
					__( '<b>Do-not-email list</b>: addresses that never get marketing email. Bounces, spam complaints and unsubscribes are added on their own; you can also add an address by hand or remove one.', 'stedica-crm' ),
					__( 'A warning at the top when something stops campaigns from going, such as a missing postal address or connection key.', 'stedica-crm' ),
				],
			},
			{
				title: __( 'Send your first campaign', 'stedica-crm' ),
				steps: [
					__( 'In <b>Settings → Email</b>, fill in the sender and the postal address, choose how email is sent and click <b>Send test</b>. Fix anything the DNS records check flags under the sender.', 'stedica-crm' ),
					__( 'Click <b>New campaign</b>, give it a name, pick a starting design and click <b>Create campaign</b>.', 'stedica-crm' ),
					__( 'Write the subject, choose the lists and segments it goes to, and click <b>Save</b>.', 'stedica-crm' ),
					__( 'Click <b>Edit content</b> to write the email in the block editor, then save and come back.', 'stedica-crm' ),
					__( 'Send yourself a test, then click <b>Send or schedule…</b>.', 'stedica-crm' ),
				],
			},
			{
				title: __( 'Good to know', 'stedica-crm' ),
				items: [
					__( 'Campaigns go only to contacts who gave consent to email or are subscribed to a list. Anyone who unsubscribed, withdrew consent, objected or bounced is left out, and checked again just before each email goes.', 'stedica-crm' ),
					__( 'Every campaign has an unsubscribe link and your postal address in its footer, and a one-click unsubscribe header for Gmail and Yahoo.', 'stedica-crm' ),
					__( 'Emails go out in batches every few minutes, up to the number per hour in <b>Settings → Email</b>. A site with little traffic sends more evenly with a real cron job.', 'stedica-crm' ),
					__( 'Opens are only an estimate: mail apps load images on their own. Clicks are the figure to trust.', 'stedica-crm' ),
				],
			},
		],
		related: [
			{ label: __( 'Email settings', 'stedica-crm' ), path: '/settings/email' },
			{ label: __( 'Segments', 'stedica-crm' ), path: '/contacts' },
		],
	} ),

	'email:record': () => ( {
		title: __( 'Campaign', 'stedica-crm' ),
		intro: __( 'One campaign: what it says, whom it goes to and, once sent, how it did.', 'stedica-crm' ),
		sections: [
			{
				title: __( 'Before you send', 'stedica-crm' ),
				items: [
					__( '<b>Details</b>: the subject, the preview text shown after it in most inboxes, and the sender. Turn on <b>Test a second subject on half the audience</b> to compare two subjects.', 'stedica-crm' ),
					__( '<b>Audience</b>: lists and segments to send to and to leave out, with how many contacts it reaches right now.', 'stedica-crm' ),
					__( '<b>Content</b>: a preview on a computer or a phone. <b>Edit content</b> opens the block editor; type {{first_name}} or use the people button in the toolbar to personalise.', 'stedica-crm' ),
					__( 'Save your changes before you edit the content or send a test.', 'stedica-crm' ),
				],
			},
			{
				title: __( 'Send or schedule', 'stedica-crm' ),
				steps: [
					__( 'Click <b>Send or schedule…</b>.', 'stedica-crm' ),
					__( 'Choose <b>Now</b>, or <b>Later</b> and a date and time in your site’s time zone.', 'stedica-crm' ),
					__( 'A scheduled campaign can go back to draft with <b>Unschedule</b>. While it sends you can <b>Pause</b>, <b>Resume</b> or <b>Cancel campaign</b>. An email already sent cannot be taken back.', 'stedica-crm' ),
				],
			},
			{
				title: __( 'After it is sent', 'stedica-crm' ),
				items: [
					__( 'How many were sent and delivered, the share who clicked, unsubscribes and emails that did not go and, with open tracking on, an estimate of opens.', 'stedica-crm' ),
					__( '<b>Clicks per link</b> and, for a subject test, how each subject did.', 'stedica-crm' ),
					__( '<b>Recipients</b>: everyone it went to, with their status. Use the audience filter <b>Campaign</b> in a segment to follow up on who clicked or did not.', 'stedica-crm' ),
					__( '<b>Duplicate</b> starts a new draft with the same content and audience. <b>Delete</b> removes a draft, sent or cancelled campaign with its report and send log.', 'stedica-crm' ),
				],
			},
		],
		related: [ { label: __( 'Email', 'stedica-crm' ), path: '/email' } ],
	} ),

	reports: () => ( {
		title: __( 'Reports', 'stedica-crm' ),
		intro: __( 'How sales, your team, your marketing and your store are doing over a period, one tab per report. Every tab downloads as CSV.', 'stedica-crm' ),
		sections: [
			{
				title: __( 'The tabs', 'stedica-crm' ),
				items: [
					__( '<b>Pipeline</b>: how much is open, what you won and lost, how fast deals close and why they are lost.', 'stedica-crm' ),
					__( '<b>Activity</b>: calls, meetings, notes and emails logged and tasks done, by person and over time.', 'stedica-crm' ),
					__( '<b>Sources</b>: new contacts and won deals by where people first came from, by campaign and by the first form they sent.', 'stedica-crm' ),
					__( '<b>Email</b>: campaigns, automation emails and cart reminders sent, delivered, opened, clicked, unsubscribed, bounced and marked as spam, over time and by email.', 'stedica-crm' ),
					__( '<b>Automations</b>: how many people started, finished, stopped or failed each automation.', 'stedica-crm' ),
					__( '<b>Store</b> (with WooCommerce or Easy Digital Downloads): revenue, orders and customers by RFM segment and by your saved segments.', 'stedica-crm' ),
					__( '<b>Quotes and invoices</b>: quotes sent and accepted, the acceptance rate, what you invoiced and collected, and what is outstanding and overdue today.', 'stedica-crm' ),
					__( '<b>Data quality</b>: how many contacts have each data-quality issue, such as a throwaway email or a name in capitals. Click an issue to see those contacts.', 'stedica-crm' ),
					__( '<b>Lead scoring calibration</b> opens the Scoring screen’s check of how well your grades predict sales.', 'stedica-crm' ),
				],
			},
			{
				title: __( 'The pipeline report', 'stedica-crm' ),
				items: [
					__( '<b>Pipeline</b> (one, or <b>All pipelines</b>) and <b>Closed and created in</b>: the last 30 or 90 days, the last 12 months, this year or custom dates.', 'stedica-crm' ),
					__( '<b>Open pipeline</b> with its weighted value, <b>Won</b> and <b>Lost</b> in the period, <b>Win rate</b>, <b>Average won deal</b>, <b>Time to win</b> and <b>New deals</b>.', 'stedica-crm' ),
					__( '<b>Forecast by expected close</b>: open and weighted value by month, with Past due, Later and No close date.', 'stedica-crm' ),
					__( '<b>Open deals by stage</b> and <b>Why deals were lost</b>.', 'stedica-crm' ),
				],
			},
			{
				title: __( 'Read the reports', 'stedica-crm' ),
				steps: [
					__( 'Pick the period: it stays the same as you switch tabs.', 'stedica-crm' ),
					__( 'Check <b>Past due</b> in the forecast: those deals should have closed already. Update their close dates or close them.', 'stedica-crm' ),
					__( 'Compare the win rate and time to win with earlier periods to see whether your process is improving.', 'stedica-crm' ),
					__( 'Look at the lost reasons: the top reason is often the most useful thing to fix.', 'stedica-crm' ),
					__( 'On <b>Sources</b>, compare new contacts with won deals: a source that brings many contacts but few sales may not be worth what it costs.', 'stedica-crm' ),
					__( '<b>Download CSV</b> to open a tab’s figures in a spreadsheet.', 'stedica-crm' ),
				],
			},
			{
				title: __( 'Good to know', 'stedica-crm' ),
				items: [
					__( 'The weighted value multiplies each deal by its stage’s win probability, set in <b>Settings → Pipelines</b>.', 'stedica-crm' ),
					__( 'Periods are in the site’s time zone. Over time, rows are days for a month or less, weeks up to six months, then months, then years.', 'stedica-crm' ),
					__( 'Emails count by the day they were sent. Opens are an estimate: mail apps open some emails on their own.', 'stedica-crm' ),
					__( '<b>Data quality</b> shows how things stand now, so it has no period.', 'stedica-crm' ),
					__( 'If sales users see only their own records, every report counts only what they can see: their own and unassigned records, and the activity, emails, runs and orders of those.', 'stedica-crm' ),
				],
			},
		],
		related: [
			{ label: __( 'Deals', 'stedica-crm' ), path: '/deals' },
			{ label: __( 'Scoring', 'stedica-crm' ), path: '/scoring/calibration' },
		],
	} ),

	store: () => ( {
		title: __( 'Store', 'stedica-crm' ),
		intro: __( 'Your store’s customers, seen as people: who buys, how often, how much and, with WooCommerce, the carts left at the checkout.', 'stedica-crm' ),
		sections: [
			{
				title: __( 'Customers', 'stedica-crm' ),
				items: [
					__( 'Totals: customers, paid orders, revenue less refunds and average order.', 'stedica-crm' ),
					__( '<b>Customers by recency and frequency</b>: a heatmap where 5 is the most recent and the most frequent. Select a number to see those customers.', 'stedica-crm' ),
					__( 'Top right are your champions. Top left bought often but not lately: win them back. Bottom right are new customers worth a second order.', 'stedica-crm' ),
					__( '<b>Segments</b>: eleven groups from Champions to Lost, with their customers and revenue. Click a segment to see its contacts.', 'stedica-crm' ),
				],
			},
			{
				title: __( 'Abandoned carts', 'stedica-crm' ),
				items: [
					__( 'Abandoned and recovered carts, their value, the <b>Recovery rate</b> and carts <b>Waiting to be recovered</b>, for the last 7, 30 or 90 days.', 'stedica-crm' ),
					__( 'The list of saved carts by status: shopping, abandoned, recovered, bought or lost.', 'stedica-crm' ),
					__( '<b>Recovery emails</b>: up to three reminders after a cart is abandoned. Set how many hours after each one goes, turn each on or off, and click <b>Edit email</b> to change its words and design.', 'stedica-crm' ),
					__( 'Only people who see all records get this tab.', 'stedica-crm' ),
				],
			},
			{
				title: __( 'Settings (CRM Admins)', 'stedica-crm' ),
				steps: [
					__( 'Turn on <b>Sync orders from WooCommerce</b> and click <b>Save settings</b>. Every order then adds or updates the buyer’s contact.', 'stedica-crm' ),
					__( 'Click <b>Import past orders</b> to bring in your history. Keeping this page open speeds it up.', 'stedica-crm' ),
					__( 'Optionally turn on <b>Save carts at checkout</b> and choose when shoppers are asked first.', 'stedica-crm' ),
					__( 'To remind shoppers, also turn on <b>Send recovery emails</b>.', 'stedica-crm' ),
					__( 'Optionally move buyers to the Customer stage after their first paid order, and add a won deal for each new paid order so store sales count in the deal reports.', 'stedica-crm' ),
				],
			},
			{
				title: __( 'Good to know', 'stedica-crm' ),
				items: [
					__( 'Orders stay in WooCommerce; the CRM keeps a copy of the figures it needs.', 'stedica-crm' ),
					__( 'Selling with Easy Digital Downloads? Turn it on in Settings, under Integrations, and its orders count here too.', 'stedica-crm' ),
					__( 'RFM scores compare each customer with your others and update every night, and straight away after a new order.', 'stedica-crm' ),
					__( 'A recovery email goes only while the cart is still abandoned, and never to shoppers who unsubscribed, withdrew consent, objected, bounced or chose not to have their cart saved.', 'stedica-crm' ),
					__( 'Abandoned carts and their settings need WooCommerce.', 'stedica-crm' ),
				],
			},
		],
		related: [
			{ label: __( 'Contacts', 'stedica-crm' ), path: '/contacts' },
			{ label: __( 'Scoring', 'stedica-crm' ), path: '/scoring' },
		],
	} ),

	scoring: () => ( {
		title: __( 'Scoring', 'stedica-crm' ),
		intro: __( 'Lead scoring tells you whom to follow up first. Every contact gets a fit score (who they are) and an engagement score (what they did lately), which together make a grade from A1 to D4.', 'stedica-crm' ),
		sections: [
			{
				title: __( 'The tabs', 'stedica-crm' ),
				items: [
					__( '<b>Overview</b>: the grade matrix (select a number to see those contacts) and the leads newly qualified in the last 14 days.', 'stedica-crm' ),
					__( '<b>Fit rules</b>: points for who a contact is, such as job title, email type, company details or tags. Fit runs from A (75 points or more) to D.', 'stedica-crm' ),
					__( '<b>Engagement rules</b>: points for what contacts do, such as page views, forms, email clicks, calls or orders. Engagement runs from 1 (75 points or more) to 4, and fades over time.', 'stedica-crm' ),
					__( '<b>Thresholds</b>: when a contact counts as qualified, which stage they move to, and the scoring options.', 'stedica-crm' ),
					__( '<b>Templates</b>: ready-made rules for six kinds of business, for CRM Admins.', 'stedica-crm' ),
					__( '<b>Calibration</b>: how often each grade turns into a customer, to check that your rules predict sales.', 'stedica-crm' ),
				],
			},
			{
				title: __( 'Set up scoring', 'stedica-crm' ),
				steps: [
					__( 'Open <b>Templates</b>, pick the one closest to your business and click <b>Preview the impact</b>, then <b>Use this template</b>.', 'stedica-crm' ),
					__( 'Adjust the rules on <b>Fit rules</b> and <b>Engagement rules</b>. Use limits so an open browser tab cannot make a lead look hot.', 'stedica-crm' ),
					__( 'Click <b>Preview the impact</b> to see how grades would change, then <b>Save and re-score</b>.', 'stedica-crm' ),
					__( 'On <b>Thresholds</b>, decide when a contact is qualified and which stage they move to.', 'stedica-crm' ),
				],
			},
			{
				title: __( 'Read the grade matrix', 'stedica-crm' ),
				items: [
					__( 'Call the top-left corner first: A1 and A2 are the right people and very engaged.', 'stedica-crm' ),
					__( 'A3 and A4 are the right people but not ready yet: nurture them.', 'stedica-crm' ),
					__( 'D1 and D2 are very engaged but a poor fit, often students, job seekers or competitors.', 'stedica-crm' ),
				],
			},
			{
				title: __( 'Good to know', 'stedica-crm' ),
				items: [
					__( 'On a contact’s page, <b>Why this score?</b> lists every rule and point behind their grade.', 'stedica-crm' ),
					__( 'Grades appear once both fit and engagement have rules.', 'stedica-crm' ),
					__( 'Only CRM Admins can change rules, thresholds and templates; everyone who sees reports can view this page.', 'stedica-crm' ),
					__( 'Use scores only to decide whom to follow up first, never for prices, eligibility, credit, insurance or hiring.', 'stedica-crm' ),
				],
			},
		],
		related: [
			{ label: __( 'Contacts', 'stedica-crm' ), path: '/contacts' },
			{ label: __( 'Today', 'stedica-crm' ), path: '/today' },
		],
	} ),

	forms: () => ( {
		title: __( 'Forms', 'stedica-crm' ),
		intro: __( 'Forms bring new contacts into the CRM from your website: your own Stedica CRM forms, and forms you already have in other form plugins.', 'stedica-crm' ),
		sections: [
			{
				title: __( 'What is on this page', 'stedica-crm' ),
				items: [
					__( 'Your Stedica CRM forms, each <b>On</b> or <b>Off</b>, and <b>New form</b>.', 'stedica-crm' ),
					__( '<b>Forms from other plugins</b>: forms in WPForms, Gravity Forms, Fluent Forms, Contact Form 7, Formidable Forms, Ninja Forms and Elementor Forms, forms built in Stedica Surveys, and the lead forms of Stedica Surveys, each with <b>Connect</b>.', 'stedica-crm' ),
				],
			},
			{
				title: __( 'Capture leads from your site', 'stedica-crm' ),
				steps: [
					__( 'Click <b>New form</b>, set it up and click <b>Create form</b>.', 'stedica-crm' ),
					__( 'In the block editor, add the <b>Stedica CRM form</b> block to a page and choose your form. It can show in the page, in a pop-up opened by a button, or slide in after a delay.', 'stedica-crm' ),
					__( 'Or connect a form from another plugin: click <b>Connect</b>, check where each field goes, turn it <b>On</b> and save.', 'stedica-crm' ),
				],
			},
			{
				title: __( 'Good to know', 'stedica-crm' ),
				items: [
					__( 'Nothing is saved from another plugin’s form until you connect it and turn it on.', 'stedica-crm' ),
					__( 'A new email address creates a contact. For someone already in the CRM, only empty fields are filled in.', 'stedica-crm' ),
					__( 'Spam is filtered without a captcha.', 'stedica-crm' ),
					__( 'Forms from other plugins appear as soon as they exist. Elementor forms are found on the pages and templates they are on, so they can be connected before anyone sends them.', 'stedica-crm' ),
					__( 'A form built in Stedica Surveys can also be connected from its Entries screen there.', 'stedica-crm' ),
					__( 'Each submission from a connected form goes on the contact’s timeline with its answers. Where the form plugin keeps the entry, the timeline links to it. Password fields are never kept.', 'stedica-crm' ),
					__( 'The Stedica CRM form block is for short lead forms. For longer forms, with steps, file uploads, calculations or payments, build the form in Stedica Surveys & Forms and connect it here. With that plugin active, the block links to it.', 'stedica-crm' ),
				],
			},
		],
		related: [ { label: __( 'Contacts', 'stedica-crm' ), path: '/contacts' } ],
	} ),

	'forms:record': () => ( {
		title: __( 'Form setup', 'stedica-crm' ),
		intro: __( 'Here you decide what a form asks, what consent it records, and what happens to the people who send it.', 'stedica-crm' ),
		sections: [
			{
				title: __( 'Set up the form', 'stedica-crm' ),
				steps: [
					__( '<b>Fields</b>: click <b>Add field</b>, give each a label and type, and choose under <b>Save to</b> which contact field or custom field it fills. Tick <b>Required</b> where needed.', 'stedica-crm' ),
					__( '<b>Consent</b>: choose what to ask consent for, such as email marketing, and write the consent statement. Its exact wording is stored with every consent.', 'stedica-crm' ),
					__( '<b>When someone sends it</b>: tags to add, a list to join, and the stage and owner for new contacts.', 'stedica-crm' ),
					__( '<b>Button and confirmation</b>: the button label, and a thank-you message or a page to send people to.', 'stedica-crm' ),
					__( 'Save, then add the form to a page with the Stedica CRM form block or the shortcode shown at the bottom.', 'stedica-crm' ),
				],
			},
			{
				title: __( 'A form from another plugin', 'stedica-crm' ),
				text: __( 'Under <b>Where each field goes</b>, check each suggestion; fields set to <b>Do not save</b> are left out of the CRM. To record consent, set the form’s checkbox to <b>Consent checkbox</b> and use the same statement here as on the form.', 'stedica-crm' ),
			},
			{
				title: __( 'Entries', 'stedica-crm' ),
				text: __( 'The <b>Entries</b> tab shows the latest submissions, whether each was saved, and what people sent. A submission needs an email address or a name to be saved.', 'stedica-crm' ),
			},
			{
				title: __( 'Good to know', 'stedica-crm' ),
				items: [
					__( 'Only people who tick the consent box join the list, and anyone who unsubscribed stays unsubscribed.', 'stedica-crm' ),
					__( 'Make the consent box required only when consent is the point of the form, such as a newsletter. Getting in touch should not depend on agreeing to marketing.', 'stedica-crm' ),
					__( 'A form turned <b>Off</b> saves nothing and disappears from your pages.', 'stedica-crm' ),
				],
			},
		],
		related: [ { label: __( 'Forms', 'stedica-crm' ), path: '/forms' } ],
	} ),

	automations: () => ( {
		title: __( 'Automations', 'stedica-crm' ),
		intro: __( 'An automation does the follow-up for you. When something happens to a contact, such as joining a list, placing an order or reaching a score, it waits, sends emails, tags, creates tasks and tells your team, one contact at a time.', 'stedica-crm' ),
		sections: [
			{
				title: __( 'What is on this page', 'stedica-crm' ),
				items: [
					__( 'Your automations, with what starts each one, when it was last changed, whether it is <b>On</b>, <b>Paused</b> or a <b>Draft</b>, and how many contacts started and finished it.', 'stedica-crm' ),
					__( '<b>New automation</b>: start from a recipe, from scratch or from a file exported from Stedica CRM.', 'stedica-crm' ),
					__( 'Use the status menu to show only the drafts, or only the automations that are on or paused.', 'stedica-crm' ),
				],
			},
			{
				title: __( 'Make your first automation', 'stedica-crm' ),
				steps: [
					__( 'Click <b>New automation</b> and pick a recipe, such as <b>Welcome series</b>. It comes in as a draft with its emails written.', 'stedica-crm' ),
					__( 'Check what starts it and each step. Steps with something to finish are marked; click one to fill it in on the right.', 'stedica-crm' ),
					__( 'On each <b>Send an email</b> step, click <b>Write this email</b> and change the email to sound like you.', 'stedica-crm' ),
					__( 'Click <b>Save</b>, then <b>Turn on</b>. From then on, contacts who meet the trigger start it.', 'stedica-crm' ),
				],
			},
			{
				title: __( 'Good to know', 'stedica-crm' ),
				items: [
					__( 'Automation emails go only to contacts who gave consent to email or are subscribed to a list. Anyone who unsubscribed, withdrew consent, objected or bounced is skipped, and the automation carries on with the next step.', 'stedica-crm' ),
					__( 'Steps run every few minutes with WordPress’s scheduled tasks, and straight after a form is sent when that form starts an automation. Dates and segments are checked every hour.', 'stedica-crm' ),
					__( 'WordPress’s scheduled tasks need visits to the site, and a page cache makes those rare. When automations fall more than 15 minutes behind, <b>Tools → Site Health</b> says so and shows the cron job to ask your host for.', 'stedica-crm' ),
					__( 'When a contact is deleted or erased, they leave every automation and its record of what was done for them goes too.', 'stedica-crm' ),
					__( 'Changes to automations are recorded in the <b>Activity log</b>.', 'stedica-crm' ),
				],
			},
		],
		related: [
			{ label: __( 'Email', 'stedica-crm' ), path: '/email' },
			{ label: __( 'Activity log', 'stedica-crm' ), path: '/audit' },
		],
	} ),

	'automations:record': () => ( {
		title: __( 'Automation', 'stedica-crm' ),
		intro: __( 'One automation: what starts it, the steps it takes, who is in it and how it did.', 'stedica-crm' ),
		sections: [
			{
				title: __( 'Build the flow', 'stedica-crm' ),
				items: [
					__( '<b>Starts when</b>, at the top, is the trigger. Click it to choose what starts the automation and, under <b>A contact can go through it</b>, whether a contact may start it <b>Only once</b>, <b>Again after finishing</b> or <b>Every time</b>.', 'stedica-crm' ),
					__( 'Click <b>+</b> between two steps to add one there. Click a step to change it on the right; its menu moves it up or down or deletes it, and duplicates it unless it splits the flow.', 'stedica-crm' ),
					__( '<b>If/else</b> and <b>Wait for something to happen</b> split the flow in two. Each branch carries on to its own end, and the steps that came after move into the first branch.', 'stedica-crm' ),
					__( 'A <b>Goal</b> is where contacts jump to as soon as it happens, from any step before it on their own branch; for example, skip the rest of the reminders once they buy. Contacts down another branch never jump to it, so give each branch its own goal if they all need one.', 'stedica-crm' ),
					__( '<b>Notify the team</b> emails the contact’s owner, users you choose, or up to 10 email addresses, such as a shared team inbox. The email links to the contact, which only CRM users can open.', 'stedica-crm' ),
					__( '<b>Notes for your team</b> is for what the automation is for. Contacts never see it.', 'stedica-crm' ),
				],
			},
			{
				title: __( 'Turn it on and change it', 'stedica-crm' ),
				steps: [
					__( 'Click <b>Save</b>. A step with something left to finish is marked in the flow; click it to see what.', 'stedica-crm' ),
					__( 'Click <b>Turn on</b>. While it is on, the trigger cannot change. <b>Pause</b> stops new contacts from starting it and holds everyone in it where they are, and emails waiting to go are not sent.', 'stedica-crm' ),
					__( 'Saving a change to an automation that is on makes a new version. People already in it finish the version they started; new people get the latest.', 'stedica-crm' ),
					__( 'The <b>⋮</b> menu duplicates the automation, exports it to a file for another site, or deletes it.', 'stedica-crm' ),
				],
			},
			{
				title: __( 'People and figures', 'stedica-crm' ),
				items: [
					__( '<b>People</b>: who is in the automation now, who finished, stopped or failed, and <b>What did the automation do?</b> for each one. <b>Take out</b> stops it for one contact.', 'stedica-crm' ),
					__( 'An automation that starts with <b>Added by hand</b> takes people from <b>Add a contact</b> here, from <b>Add to an automation</b> on a contact’s page, or from the same bulk action on the contact list.', 'stedica-crm' ),
					__( '<b>Totals and versions</b>: how many are in it, finished, stopped and failed, and each version with how many contacts are on it.', 'stedica-crm' ),
					__( 'On a phone you can see the flow, turn the automation on and pause it. Edit it on a larger screen.', 'stedica-crm' ),
				],
			},
		],
		related: [ { label: __( 'Automations', 'stedica-crm' ), path: '/automations' } ],
	} ),

	import: () => ( {
		title: __( 'Import contacts', 'stedica-crm' ),
		intro: __( 'Bring contacts in from a CSV file exported from Excel, Google Sheets or another CRM. People already in the CRM are matched by email address.', 'stedica-crm' ),
		sections: [
			{
				title: __( 'Move from another system', 'stedica-crm' ),
				steps: [
					__( 'Under <b>Move from another system</b>, choose where your contacts are now: another CRM or email plugin on this site, HubSpot, Mailchimp, or the site’s own WordPress users.', 'stedica-crm' ),
					__( 'For HubSpot, paste a private app access token; for Mailchimp, an API key. The key is used only while the import runs and is never saved. For WordPress users, choose the roles to import.', 'stedica-crm' ),
					__( 'Check what will come over: how many contacts, companies, tags and notes, each list with its members, and where each value goes. Choose <b>Create a new field</b>, an existing field or <b>Do not import</b> for each one.', 'stedica-crm' ),
					__( 'If these people agreed to receive email from you, tick the consent box so subscribed members join their lists. Without it, nobody is added to a list.', 'stedica-crm' ),
					__( 'Click <b>Import contacts</b> and keep the page open until it finishes. The report shows what came over, including unsubscribes, bounces and notes.', 'stedica-crm' ),
				],
			},
			{
				title: __( 'What a move brings over', 'stedica-crm' ),
				items: [
					__( 'Contacts with their names, phone, job title, company and stage; tags; lists with each member’s status; custom fields; and notes.', 'stedica-crm' ),
					__( 'Other plugins on this site are read straight from their tables, so they can be deactivated first. Nothing is changed in them.', 'stedica-crm' ),
					__( 'Unsubscribes come over as unsubscribes, and people who unsubscribed from all email get their email consent recorded as withdrawn. Bounced and complained addresses are suppressed. Nobody who said no is subscribed again.', 'stedica-crm' ),
					__( 'Running the same import again adds nothing twice: tags, lists and companies are matched by name, and each note is added once.', 'stedica-crm' ),
					__( 'WordPress users become contacts linked to their accounts, with the billing phone, company and country from WooCommerce. Only people who may list the site’s users can import them.', 'stedica-crm' ),
				],
			},
			{
				title: __( 'Import a file', 'stedica-crm' ),
				steps: [
					__( 'Click <b>Choose a CSV file</b>. The first row must hold the column names; files can have up to 200,000 rows.', 'stedica-crm' ),
					__( 'Match each column to a contact field. The CRM suggests matches from English or Spanish column names. Set columns you do not need to <b>Do not import</b>.', 'stedica-crm' ),
					__( 'Under <b>When an email address is already in the CRM</b>, choose to update the existing contact (empty cells never erase data) or skip the row.', 'stedica-crm' ),
					__( 'Optionally tag every imported contact, and choose an owner and a stage for new contacts.', 'stedica-crm' ),
					__( 'To add everyone to a list, choose it and confirm they agreed to receive messages from you.', 'stedica-crm' ),
					__( 'Click <b>Import contacts</b> and keep the page open until it finishes.', 'stedica-crm' ),
				],
			},
			{
				title: __( 'Good to know', 'stedica-crm' ),
				items: [
					__( 'You need at least one column for Email, First name, Last name or Full name. A full name column can be split into first and last names.', 'stedica-crm' ),
					__( 'A company column links contacts to companies, creating any that are new. A tags column adds tags, separated by commas.', 'stedica-crm' ),
					__( 'When it finishes you see how many contacts were created, updated and skipped. <b>Download all problems as CSV</b> gives you the rows to fix and import again.', 'stedica-crm' ),
					__( 'People who unsubscribed from the list, withdrew email consent or objected are never added to it.', 'stedica-crm' ),
					__( 'The uploaded file is deleted when the import finishes.', 'stedica-crm' ),
				],
			},
		],
		related: [ { label: __( 'Contacts', 'stedica-crm' ), path: '/contacts' } ],
	} ),

	audit: () => ( {
		title: __( 'Activity log', 'stedica-crm' ),
		intro: __( 'Who did what in the CRM, and when: a record for accountability and for answering “who changed this?”.', 'stedica-crm' ),
		sections: [
			{
				title: __( 'What is on this page', 'stedica-crm' ),
				items: [
					__( 'One line per event: <b>When</b>, <b>Who</b>, <b>What</b> they did, and the record or setting involved.', 'stedica-crm' ),
					__( 'Events include records created, changed, imported, exported, merged and deleted, consent recorded by hand, changes to settings, stages, fields and scoring, automations turned on or paused, quotes and invoices sent, answered, voided and paid, and client portal access and files.', 'stedica-crm' ),
					__( 'For changes, the names of the fields that changed.', 'stedica-crm' ),
				],
			},
			{
				title: __( 'Good to know', 'stedica-crm' ),
				items: [
					__( 'It stores field names, never their values, so it keeps no personal data that you later erase.', 'stedica-crm' ),
					__( 'Entries are kept for 90 days by default. Change it in <b>Settings → General</b>.', 'stedica-crm' ),
					__( 'Only CRM Admins and Managers can see the activity log.', 'stedica-crm' ),
				],
			},
		],
		related: [ { label: __( 'Settings', 'stedica-crm' ), path: '/settings' } ],
	} ),

	setup: () => ( {
		title: __( 'Setup', 'stedica-crm' ),
		intro: __( 'A checklist of what to do after installing, so you start working soon and nothing important is missed. Nothing in the CRM waits for it: every page works whether you finish it or not.', 'stedica-crm' ),
		sections: [
			{
				title: __( 'What is on this page', 'stedica-crm' ),
				items: [
					__( 'How many steps are done, and the next one, already open.', 'stedica-crm' ),
					__( '<b>Start here</b>: what most sites need first.', 'stedica-crm' ),
					__( '<b>When you are ready</b>: what you can add later. These never keep the card on <b>Today</b> open.', 'stedica-crm' ),
				],
			},
			{
				title: __( 'Work through a step', 'stedica-crm' ),
				steps: [
					__( 'Click a step to open it and read what it is for.', 'stedica-crm' ),
					__( 'Fill it in here, or click its button to go to the right page. <b>Back to setup</b> at the top of that page brings you back.', 'stedica-crm' ),
					__( 'Most steps tick themselves when the site shows they are finished. For the rest, click <b>Mark as done</b>.', 'stedica-crm' ),
					__( 'If a step does not apply to you, click <b>Skip for now</b>. <b>Undo</b> brings it back.', 'stedica-crm' ),
				],
			},
			{
				title: __( 'Good to know', 'stedica-crm' ),
				items: [
					__( 'Only people who manage settings see this page and the card on <b>Today</b>.', 'stedica-crm' ),
					__( '<b>Hide from Today</b> puts the card away. To come back here, open <b>Settings</b>, stay in the <b>General</b> section and click <b>Open the setup checklist</b>.', 'stedica-crm' ),
					__( 'A site that already had contacts when this list arrived starts with the card hidden.', 'stedica-crm' ),
				],
			},
		],
		related: [
			{ label: __( 'Today', 'stedica-crm' ), path: '/today' },
			{ label: __( 'Settings', 'stedica-crm' ), path: '/settings' },
		],
	} ),

	settings: () => ( {
		title: __( 'Settings', 'stedica-crm' ),
		intro: __( 'Shape the CRM to your business: how it works for your team, the information you keep, and how deals and tracking behave. Only CRM Admins can change settings.', 'stedica-crm' ),
		sections: [
			{
				title: __( 'The sections', 'stedica-crm' ),
				items: [
					__( '<b>General</b>: the phone app’s address, whether sales users see only their own and unassigned records, how long the activity log is kept, task reminders on phones and computers, and whether deleting the plugin deletes all CRM data.', 'stedica-crm' ),
					__( '<b>Custom fields</b>: the extra information you keep on contacts, companies and deals, such as plan, budget or birthday. Tick <b>Sensitive information</b> for health, beliefs, finances and similar details.', 'stedica-crm' ),
					__( '<b>Lifecycle stages</b>: the steps of your sales process, from Subscriber to Customer. Rename, reorder, add or remove them.', 'stedica-crm' ),
					__( '<b>Pipelines</b>: your deal pipelines, their stages and win probabilities, the currency, when a deal needs attention, and lost reasons.', 'stedica-crm' ),
					__( '<b>Products</b>: the catalogue for deal line items.', 'stedica-crm' ),
					__( '<b>Quotes and invoices</b>: your business details and logo, numbering, taxes, validity and due dates, the notes and terms new ones start with, how to pay, the paper size and paying online.', 'stedica-crm' ),
					__( '<b>Tags & lists</b>: rename, add or delete tags, and manage lists with their subscribed, unsubscribed and waiting counts. Tick <b>On the preferences page</b> for lists anyone who gets your emails may join.', 'stedica-crm' ),
					__( '<b>Email</b>: the sender, the postal address for the footer, a check of your sending domain’s DNS records, the connections that send your email, click and open tracking, double opt-in and how many emails go per hour.', 'stedica-crm' ),
					__( '<b>Mailboxes</b>: shared mailboxes the CRM reads, so emails with your contacts appear on their timelines.', 'stedica-crm' ),
					__( '<b>Integrations</b>: the plugins the CRM listens to, such as course, membership, booking and support plugins, the abilities AI assistants may use, and AI assist. Each is off until you turn it on.', 'stedica-crm' ),
					__( '<b>Company data</b>: company logos, the public registries you can look companies up in, the Companies House key, and the check that email domains take mail.', 'stedica-crm' ),
					__( '<b>Tracking & privacy</b>: website activity (off until you turn it on), visitor rules by region, how long visits are kept, and page groups.', 'stedica-crm' ),
				],
			},
			{
				title: __( 'Connect the plugins you use', 'stedica-crm' ),
				steps: [
					__( 'Open <b>Integrations</b>. Plugins active on your site can be ticked; the others say <b>Not active on this site</b>.', 'stedica-crm' ),
					__( 'Tick the plugins to listen to and click <b>Save settings</b>. From then on, what people do in them appears on their contact’s timeline.', 'stedica-crm' ),
					__( 'With Easy Digital Downloads, click <b>Import past orders</b> to bring in your history.', 'stedica-crm' ),
					__( 'Start automations from the new triggers under Courses, Memberships, Subscriptions, Bookings, Support and Surveys, and give them points on the Scoring screen.', 'stedica-crm' ),
				],
			},
			{
				title: __( 'Connect a mailbox', 'stedica-crm' ),
				steps: [
					__( 'Open <b>Mailboxes</b> and click <b>Add a mailbox</b>.', 'stedica-crm' ),
					__( 'Enter its name and email address, the <b>IMAP server</b>, <b>Port</b> and <b>Security</b> your provider gives, the <b>User name</b> and the <b>Password</b>. Use an app password if your provider offers one.', 'stedica-crm' ),
					__( 'Under <b>Folders</b>, list the folders to read, one per line. Up to five. Add your Sent folder to log the mail you send, or put a listed mailbox’s address in Bcc.', 'stedica-crm' ),
					__( 'Click <b>Test connection</b>, then <b>Save mailbox</b>. The CRM reads it every five minutes; <b>Check now</b> reads it at once.', 'stedica-crm' ),
				],
			},
			{
				title: __( 'Check your sending domain', 'stedica-crm' ),
				steps: [
					__( 'Open <b>Email</b>. Under the sender, the CRM checks SPF, DKIM and DMARC for the domain of your <b>From address</b>.', 'stedica-crm' ),
					__( 'For a record that is missing or wrong, it says what to change, and gives the values to copy when it knows them; otherwise it sends you to your email provider for them. Make the change where your domain’s DNS is managed.', 'stedica-crm' ),
					__( 'To check DKIM, enter your provider’s selector under <b>DKIM selector (optional)</b> and save.', 'stedica-crm' ),
					__( 'Click <b>Check again</b>. Changes can take from a few minutes to a day to show.', 'stedica-crm' ),
				],
			},
			{
				title: __( 'Set up the CRM for the first time', 'stedica-crm' ),
				steps: [
					__( 'On <b>Lifecycle stages</b> and <b>Pipelines</b>, name the steps the way your team talks about them.', 'stedica-crm' ),
					__( 'On <b>Custom fields</b>, add the information you need beyond name, email and phone.', 'stedica-crm' ),
					__( 'On <b>Tags & lists</b>, create the lists people can join, such as a newsletter.', 'stedica-crm' ),
					__( 'On <b>General</b>, decide whether sales users see only their own records, then give your team CRM roles in WordPress <b>Users</b>.', 'stedica-crm' ),
				],
			},
			{
				title: __( 'Good to know', 'stedica-crm' ),
				items: [
					__( 'Removing a stage that holds contacts or deals asks where to move them.', 'stedica-crm' ),
					__( 'A custom field’s type cannot change once it holds values. Sensitive fields stay out of exports and lead scoring.', 'stedica-crm' ),
					__( 'Nobody is tracked until they allow statistics in a cookie banner that supports the WP Consent API, so install one before you turn this on.', 'stedica-crm' ),
					__( 'Integrations add people they do not know as contacts, matched by WordPress account or email address. They never subscribe anyone to a list or record consent.', 'stedica-crm' ),
					__( 'Abilities act as the WordPress user the AI assistant signed in as, and can do only what that user’s CRM role allows.', 'stedica-crm' ),
					__( 'AI assist sends a record to the AI service connected to WordPress only when someone clicks <b>Summarise</b> or <b>Draft with AI</b>. Email addresses, phone numbers and custom fields are never sent.', 'stedica-crm' ),
					__( 'A mailbox logs only email from or to people already in the CRM, and never marks mail as read, moves it or deletes it. Everyone who can see a contact can read the email logged on it.', 'stedica-crm' ),
					__( 'Push reminders go through each browser’s own push service, encrypted so it cannot read them. Each person turns them on for their own devices under <b>This device</b> in the phone app.', 'stedica-crm' ),
					__( 'Logos come only from each company’s own website. A registry receives only what someone types in the lookup; the SEC also receives your site’s name and admin email, as it asks.', 'stedica-crm' ),
				],
			},
		],
		related: [
			{ label: __( 'Scoring', 'stedica-crm' ), path: '/scoring/thresholds' },
			{ label: __( 'Activity log', 'stedica-crm' ), path: '/audit' },
		],
	} ),
};

/**
 * The manual for a key, or a short note when there is none.
 *
 * @param {string} key Screen id, or "<id>:record".
 * @return {Object} Manual.
 */
export function manualFor( key ) {
	const manual = MANUALS[ key ] || MANUALS[ key.split( ':' )[ 0 ] ];
	return manual
		? manual()
		: {
				intro: __( 'There is no manual for this page yet.', 'stedica-crm' ),
				sections: [],
		  };
}
