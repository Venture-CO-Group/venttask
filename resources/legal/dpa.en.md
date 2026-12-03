# ventTask — Data Processing Agreement

> DRAFT — requires legal review before publication.

Effective: [date of publication]

Last amended: 2 December 2026 (AI: subtask breakdown and task summary; public board link; outgoing webhooks); before that 30 November 2026 (AI assistant, public forms, Google Drive, browser notifications, task from e-mail)

## 1. The parties and the subject of the agreement

This data processing agreement (the "Agreement") is an inseparable annex of the ventTask Terms of Service (the "Terms") and is a contract under Article 28(3) of Regulation (EU) 2016/679 (GDPR).

- Controller: the Customer, that is the organisation that runs a workspace in ventTask and decides on the processing of the workspace's content (the "Customer" or "you").
- Processor: Venture CO Group Kft. (registered office: 1036 Budapest, Pacsirtamező utca 65. VI. em. 4. ajtó, Hungary; company registration number: 01 09 437392; tax number: 32687062-1-41; e-mail: support@ventureco.app; "ventTask" or "we").

You accept the Agreement by accepting the Terms; no separate signature is needed. If the Agreement and the Terms differ, the Agreement prevails in matters of data processing.

The Agreement does not cover data for which ventTask itself is the controller (users' Venture account data, the service's own operational data: logs, security, and later billing); the Privacy Notice covers those.

## 2. Nature, purpose and duration of the processing

- Subject and purpose: ventTask processes the workspace content on the Customer's behalf in order to provide the task and project management service: managing projects and tasks, comments, file attachments, notifications, search, Asana import and export, public forms, the public (read-only) board link, outgoing webhooks, task from e-mail, Google Drive links, browser notifications and, if the Customer turns it on, the AI assistant.
- Nature: storage, organisation, retrieval, building a search index, display, sending notifications, import, export, erasure; with the AI assistant turned on, sending the request and minimised data to the AI provider (section 3).
- Duration: for the term of the contract under the Terms, and after its termination for the period set out in section 10.

## 3. Data subjects and categories of data

- Data subjects: members and guests of the Customer's workspace, invited persons, people who submit public forms, and persons the workspace content is about.
- Data: name, e-mail address, initials derived from names; workspace memberships and roles; tasks, comments (rich text), file attachments, labels, custom field values; the activity and audit log; notification settings and notifications; invitation e-mail addresses; for an Asana import, the uploaded export files or the Asana personal access token (see below); the name, e-mail address, answers and attached files of public form submitters; for tasks made from e-mail, the message's subject, text and attachments; Google Drive link data (name, type, link); metadata of AI assistant requests (see below).
- Special categories of data: the service is not designed for processing special categories of data. If the Customer uploads such data, the Customer is responsible for the legal basis and the necessary measures.
- Asana token: we store the token encrypted, only for the duration of the import run, and delete it at the end of the run (whether it succeeds or fails); it is never written to a log.

### Public forms

- The submitter's name and e-mail address are kept with the submission record for 12 months after submission, then deleted (the task stays); they are deleted earlier if the task is permanently deleted.
- Attached files are scanned for malware before anyone can open them.
- The submitter's IP address is not stored; against abuse we count with a one-way fingerprint (hash) of the IP address, for at most one hour.
- The submitter gets no access to the workspace. If the Customer turns it on, the submitter receives a confirmation e-mail through ventMail.

### Public board link

- It works only if the Customer (the project admin, or the workspace owner or an admin) has turned it on for the project; turning it on and sharing it are the Customer's instructions (section 4). The Customer is responsible for sharing the link.
- What the link makes visible to anyone: the workspace and project names, the section names, the task titles and whether they are done, and only if the Customer turns them on: the assignees' initials, due dates and labels. Never task descriptions, comments, files, custom fields, names, e-mail addresses, subtasks or private tasks.
- A private project cannot have a link; a project made private loses its link at once. The Customer can regenerate or turn off the link at any time and can turn off all public links in the workspace.
- The secret part of the link is stored only as a hash and an encrypted copy, and never logged. We store nothing about the person opening it (no cookies, no IP address; the overload counter lives for at most one minute); the page is not indexable and sends no referrer.

### Outgoing webhooks

- Works only when the Customer (a workspace owner or admin) sets up an endpoint; the endpoint's address, the events and the project filter are the Customer's instruction (section 4). The system behind the endpoint is the Customer's choice, not a sub-processor (section 7): the Customer is the controller of the data passed on to it and is responsible for the legal basis of passing it on.
- What leaves: the event's type and time, the workspace's identifier and the event's data in the shape of the `/v1` API (task, comment, project, new member — names and identifiers, with the content), but only what the person who set up the endpoint can see; a private project or private task they cannot see is never sent. E-mail addresses are not sent; nothing is sent during an import.
- Security: signed requests (HMAC-SHA256, the key stored encrypted, with a 24-hour overlap when it is replaced), HTTPS, only to public internet addresses (443 / 8443), the address checked again before every delivery, no redirects followed.
- Retention: the data sent for 7 days (for resending), the delivery log (no content) for 30 days; the content of the receiver's answer is not stored. At most 8 retries over about a day; after 3 days of failures in a row, or when the person who set it up is no longer an admin, the endpoint is switched off.

### AI assistant

- It works only if the Customer (an owner or admin) has turned it on for the workspace; it is off by default. Turning it on is the Customer's instruction (section 4).
- Sent to Anthropic: the user's request (prompt); the names and identifiers of the projects, sections and templates the user can see; the names and identifiers of the workspace members; today's date, the user's time zone and language; and, for projects the prompt names, the titles and fields (section, assignee, start and due date, priority) of the open tasks the user can see.
- For a subtask breakdown (breaking an open task down into subtasks), in addition: the task's title and description (as plain text), the titles of its existing subtasks, and the names and identifiers of the members of the task's project.
- For a task summary, in addition: the task's title and description, and the last 50 comments on the task that the requesting user can see (the author's display name, the time and the comment's plain text) — including other users' comments, but only those the requesting user can see on the task themselves. For an imported comment, the author name is the external author's original name. Recognisable e-mail addresses written into the description or a comment are replaced with "[email]" before sending.
- Never sent: the members' e-mail addresses, files, data of other workspaces, tasks or comments the user cannot see, and — outside the two features above — task descriptions and comments.
- The model only returns a plan. Nothing is saved until the user explicitly clicks "Apply"; the changes are then made under the user's permissions, with the usual checks and audit logging, and can be undone for a short time.
- What we store: not the content of the request, the plan or the summary. For each request we keep one row: identifiers, time, the purpose of the request (plan, subtask breakdown or summary), model, token counts, the names of the tools used, the number of changes, the status and a fingerprint (hash) of the plan or the summary. A summary is stored only if the user inserts it as a comment; from then on it is handled like the task's other comments. These rows are deleted after 13 months; when the user's Venture account is deleted, the account identifier is removed from them.

## 4. The Customer's instructions and responsibilities

- ventTask processes the data only on the Customer's documented instructions. Instructions are the Terms, this Agreement, and the settings and actions performed by the Customer (and its users) in the ventTask interface (for example inviting a member, starting an import, an export or a deletion).
- If in our opinion an instruction infringes the GDPR or other data protection law, we inform you immediately.
- If Union or Member State law requires ventTask to process data other than as instructed, we inform you before processing, unless that law prohibits this on important grounds of public interest.
- We do not use the data for our own purposes: we do not use it for advertising, do not sell it, and do not use it to train artificial intelligence; we require the same of the AI provider. Data is processed with artificial intelligence only by the AI assistant, and only if the Customer has turned it on (section 3).
- The Customer is responsible for the processing having a legal basis and for informing the data subjects (for example invited persons).

## 5. Confidentiality

ventTask gives access to the data only to those staff members who need it for their work and who have committed themselves to confidentiality or are under a statutory obligation of confidentiality.

## 6. Technical and organisational measures (Article 32 GDPR)

- Encrypted connections (HTTPS, TLS) everywhere.
- Workspace data is separated at database level with row-level security; for another workspace's data the system answers "not found".
- Private projects and private tasks are visible, even within the workspace, only to authorised people.
- Role-based access within the workspace (owner, admin, member, guest).
- Sign-in with the Venture account (ventSSO); ventTask holds no passwords.
- Secrets are kept only in the environment configuration, never in the source code.
- Uploaded files are scanned for malware (by ventSec, Venture CO Group Kft.'s own service); downloads are always delivered as files (attachments); image previews are re-encoded.
- Rich text is stored as a filtered structure, never as raw HTML.
- Every data-changing action is recorded in an audit log; the log stores identifiers, not personal data as text.
- Rate limiting against abuse.
- Data is located in the European Union (sections 7 and 8).
- Daily encrypted backups in storage protected against modification and deletion (object lock), kept for 30 days; weekly restore tests.

We adapt the measures to the state of the art; we do not lower the level of protection during the term of the Agreement.

## 7. Sub-processors

The Customer gives ventTask general authorisation to engage the sub-processors below. With each of them we have a contract complying with Article 28(4) GDPR that contains data protection obligations at least equivalent to this Agreement [to be verified], and we remain fully liable for their performance.

- The Constant Company, LLC (Vultr; United States): servers and database, in the European Union. [to be verified: exact region.] Transfer safeguard: EU–US Data Privacy Framework and/or standard contractual clauses (SCC). [to be verified]
- Wasabi Technologies LLC (United States): file and backup storage in the European Union. [to be verified: exact region.] Transfer safeguard: EU–US Data Privacy Framework and/or standard contractual clauses (SCC). [to be verified]

- Anthropic, PBC (United States): processing AI assistant requests (Claude model), only in workspaces where the Customer has turned the assistant on. Under the terms agreed with it, it may not use the data to train its models. Processing location: United States. [to be verified: exact processing location, availability of EU processing, Anthropic's retention period, contractual training exclusion.] Transfer safeguard: standard contractual clauses (SCC) and/or the EU–US Data Privacy Framework. [to be verified]

ventTask runs the search engine (Meilisearch) and the real-time server (Laravel Reverb) on its own servers; they are not sub-processors.

Not sub-processors: Google, to which a user connects their own Google account by their own choice (with the "drive.file" permission only; we never download file contents and send it no workspace content), and browsers' push services (for example Google, Mozilla, Apple, Microsoft), through which only a signal without content passes. Inbound e-mails are received by ventMail.

Venture CO Group Kft.'s own services (ventSSO – sign-in, ventMail – e-mail sending, ventSec – malware scanning, ventCookie – cookie consent) are not sub-processors: they are operated by the same legal entity. ventMail's hosting provider is OVH, in the European Union. [to be verified]

We announce any new or replaced sub-processor at least 30 days in advance, by e-mail and in the interface. During this period you may object on reasonable grounds; if we cannot resolve the objection, you may terminate the contract free of charge before the change takes effect and export your data.

## 8. Transfers outside the EU

Data is stored in the European Union. Data may go to a third country only in the cases and with the mechanisms set out in section 7: a European Commission adequacy decision (EU–US Data Privacy Framework, Article 45 GDPR) or standard contractual clauses adopted by the European Commission (Article 46(2)(c) GDPR), with supplementary measures where needed. [to be verified]

## 9. Assistance

- Data subject rights: in the ventTask interface you can view, export, correct and delete workspace data, and so fulfil data subject requests (Articles 15–22 GDPR). If a data subject contacts us directly about workspace data, we forward the request to you without delay and do not answer it on the merits ourselves.
- Security, incidents, impact assessment: based on the information available to us, we help you fulfil your obligations under Articles 32–36 GDPR (security of processing, breach notification, data protection impact assessment, prior consultation).
- Personal data breach: if we become aware of a breach affecting workspace data, we notify you by e-mail without undue delay and provide the information required by Article 33(3) GDPR as soon as it is available. [to be verified: committing to a specific deadline (for example 48 hours).]
- Data protection contact person: Vezér Tamás Dániel, support@ventureco.app.

## 10. Deletion and return of data

- You can export the workspace data at any time during the contract.
- Public form submitters' names and e-mail addresses are deleted 12 months after submission, and the AI assistant request log after 13 months (section 3).
- After the workspace is deleted (the contract ends) you can still export the data for 30 days. After that we permanently delete the data, together with the stored files, unless Union or Member State law requires further storage.
- Data is removed from the daily backups when their 30-day retention period ends; until then backups are used only for restoration.
- On request we confirm the deletion in writing.

## 11. Audits

We make available to you all information necessary to demonstrate compliance with the Agreement. We demonstrate compliance primarily in writing (questionnaire, description of the technical and organisational measures). If that is not sufficient, we allow an on-site audit by you or by an independent auditor bound by confidentiality, at a time agreed at least 30 days in advance, during working hours, without prejudice to other customers' data and to confidentiality, at most once a year, unless a personal data breach or an authority's procedure justifies it. You bear the cost of the audit, unless it reveals a material breach of the Agreement.

## 12. Liability, term, amendment

The parties are liable under Article 82 GDPR. The Agreement takes effect and ends together with the Terms; section 10 survives termination. We may amend the Agreement under the rules for amending the Terms (at least 30 days' advance notice, by e-mail and in the interface). The Agreement is governed by Hungarian law; section 16 of the Terms applies to disputes.
