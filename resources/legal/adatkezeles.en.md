# ventTask — Privacy Notice

> DRAFT — requires legal review before publication.

Effective: [date of publication]

Last amended: 2 December 2026 (AI: subtask breakdown and task summary; public board link; outgoing webhooks); before that 30 November 2026 (AI assistant, public forms, Google Drive, browser notifications, task from e-mail)

This notice explains what personal data we process when you use ventTask (task.ventureco.app), why, for how long, to whom we disclose it, and what you can do if you have a question or request. It is the information required by Articles 13 and 14 of Regulation (EU) 2016/679 (GDPR).

In short: sign-in is handled by the Venture account, and we store no passwords. Data stays in the European Union. We use artificial intelligence only if a workspace owner or admin turns on the AI assistant (it is off by default). No advertising, no tracking cookies, and we never sell data.

## 1. Who processes your data?

- Controller: Venture CO Group Kft. (registered office: 1036 Budapest, Pacsirtamező utca 65. VI. em. 4. ajtó, Hungary; company registration number: 01 09 437392; tax number: 32687062-1-41; e-mail: support@ventureco.app). "ventTask" or "we" in this notice.
- Data protection contact person: Vezér Tamás Dániel, support@ventureco.app. [to be verified: whether a data protection officer under Article 37 GDPR must be designated.]

## 2. We process data in two roles

- As controller: the data of your Venture account used in ventTask, and the service's own operational data (logs, security, abuse prevention, and later billing). This notice covers it.
- As processor: the content of a workspace (tasks, comments, files, member data within the workspace). The controller of this data is the organisation (the Customer) that runs the workspace; we process it on its behalf, under the data processing agreement concluded with it. Send such requests (for example deleting a comment) to the workspace owner or an admin; if you write to us, we forward the request to them.

## 3. What data do we process, and where does it come from?

- Account and sign-in: sign-in is handled by the Venture account (ventSSO); ventTask never receives or stores passwords. On sign-in we receive your account identifier, your name and your e-mail address from ventSSO. ventSSO is also operated by Venture CO Group Kft.
- Profile: your profile language and time zone; initials derived from your name (avatar).
- Memberships: which workspaces you belong to, and in which role (owner, admin, member, guest).
- Invitations: the invited person's e-mail address. We receive it not from you but from the person who invites you.
- Workspace content (on the Customer's behalf): tasks, comments (rich text), file attachments, labels, custom field values, the activity and audit log.
- Notification settings and notifications sent.
- Browser notifications (if you turn them on): the subscription your device's browser gives us (endpoint and keys), encrypted. Notifications are sent without content: only a signal passes through the browser's push service, and your device fetches the text directly from us.
- Google Drive (if you connect it): your Google account's e-mail address and domain, and an encrypted access token. We ask for the "drive.file" permission only: ventTask sees only the files you pick. We never download file contents; only the file's name, type and link are saved on the task.
- Calendar feed and task from e-mail (if you turn them on): the secret token of your personal feed link and of your personal inbound address. An e-mail sent to the inbound address becomes a task from its subject, text and attachments; we accept it only from your Venture account's verified e-mail address.
- Asana import: the uploaded Asana export files, or an Asana personal access token. We store the token encrypted, only for the duration of the import run, and delete it at the end of the run (whether it succeeds or fails); it is never written to a log.
- Technical data: request logs needed for security and abuse prevention. Logs contain identifiers only, never personal data as text.

We carry out no automated decision-making or profiling.

### The AI assistant (Claude)

- The owner or an admin of a workspace can turn on the Claude AI assistant for that workspace. It is off by default; while it is off, no data goes to the AI provider.
- When you use it, your request (prompt) and minimised workspace data are sent to Anthropic for processing: the names and identifiers of the projects, sections and templates you can see; the names and identifiers of the workspace members; today's date, your time zone and your language; and, for projects your prompt names, the titles and fields (section, assignee, start and due date, priority) of the open tasks you can see.
- If you have a task broken down into subtasks, the task's title and description, the titles of its existing subtasks, and the names and identifiers of the members of the task's project are sent as well.
- If you have a task summarized, the task's title and description and the last 50 comments on the task that you can see (the author's display name, the time and the text) are sent as well — other people's comments too, but only those you can see yourself. So if someone commented on that task, their text goes to Anthropic too (for an imported comment, also the external author's original name); recognisable e-mail addresses written into the description or a comment are replaced with "[email]" before sending.
- Never sent: the members' e-mail addresses, files, data of other workspaces, tasks or comments you cannot see, and — outside the two features above — task descriptions and comments.
- The assistant only proposes a plan. Nothing is saved until you explicitly click "Apply"; the changes are then made in your name, with your own permissions, and can be undone for a short time. There is no automated decision: a person decides on every change.
- We do not store the content of the request, the plan or the summary. For each request we keep one row only: identifiers (who, in which workspace), time, the purpose of the request, model, token counts, the names of the tools used, the number of changes, the status and a fingerprint (hash) of the plan or the summary. A summary is kept only if you insert it as a comment yourself (marked "AI-assisted"). These rows are deleted after 13 months; if you delete your Venture account, your account identifier is removed from them. Logs contain no content.
- The controller of this data is also the Customer (who runs the workspace); we act as processor and Anthropic as sub-processor (sections 6 and 7, and the data processing agreement).

### People who submit public forms

A workspace can publish a public form, for example to receive requests. If you fill in such a form, this part is for you, even if you are not a ventTask user.

- Controller: the organisation (the Customer) that published the form. ventTask processes your data on its behalf, as a processor. Send requests (for example access or deletion) to that organisation first; if you write to us, we forward them.
- What data: your name (if the form asks for it), your e-mail address, your answers, and the files you attach, if the form allows it.
- Purpose: recording and handling your request. Your submission becomes a task in the Customer's workspace, where the workspace's authorised members see it. You do not get access to the workspace.
- Legal basis: determined by the Customer (the controller).
- Retention: your name and e-mail address are deleted 12 months after you submit; the task stays. If the task is permanently deleted, this data is deleted with it. Your answers and files are kept by the Customer as part of the task until it deletes them or the workspace ends (section 5).
- Files: attached files are scanned for malware before anyone can open them.
- IP address: not stored. Against mass submissions we count with a one-way fingerprint (hash) of the IP address, for at most one hour.
- Confirmation e-mail: if the Customer turns it on, we send a confirmation to the e-mail address you gave, with the request's title and reference number, through ventMail (Venture CO Group Kft.'s own service).
- Cookies: section 9 applies to the form page too.

### Public board link

A workspace can show a project's board through a public, read-only link. This part says what is visible then, and what we process about the person who opens the link.

- Controller: the Customer that turned the link on (through the project admin) is the controller of the data shown on the board; we act as processor.
- What is visible: the workspace and project names, the section names, the task titles and whether they are done, and only if the admin turns them on: the assignees' initials, due dates and labels. Never names, e-mail addresses, descriptions, comments, files or private tasks. In a small team even initials can identify someone — if you work in the workspace and your initials appear on a public board, you can ask the project admin to turn them off.
- The person opening the link: does not need to sign in; we set no cookies and do not store their IP address; to prevent overload we keep a counter tied to the IP address for at most one minute. The page is not indexed by search engines and sends no referrer when the visitor moves on.
- The link can end at any time: the admin can turn it off or regenerate it, the workspace owner or an admin can turn off all public links, and if the project is made private its link ends at once.

### Outgoing webhooks

A workspace owner or admin can have ventTask send notices about certain events to an external system of their choice (a webhook endpoint).

- Controller: the Customer using the workspace is the controller of the data sent; we send it as a processor, and the receiving system is the Customer's choice, not our processor. What happens to the data there is decided by the Customer (and whoever runs the receiving system) — if you have a question about it, ask the workspace admin.
- What about you may leave: your name and identifier (if you wrote a comment, are an assignee, or joined the workspace), the text of your comment, and the data in tasks and projects — but only what the person who set up the endpoint can see in the workspace. Your e-mail address is not sent. Nothing is sent during an import.
- How long we keep it: the data sent for 7 days (so a failed delivery can be resent), the delivery log (event type, time, response code — no content) for 30 days. We do not store the content of the receiving system's answers.
- Security: every request is signed (HMAC-SHA256) and goes over an encrypted connection (HTTPS), only to public internet addresses; the endpoint's secret key is stored encrypted.

## 4. Why, and on what legal basis?

- Sign-in with the Venture account, profile, memberships, invitations, notifications, providing the service: performance of a contract (Article 6(1)(b) GDPR).
- Security logs, abuse prevention, protecting the service: legitimate interest (Article 6(1)(f) GDPR). It is in our and our users' interest that the service is secure; the logs contain identifiers only and are kept for a limited time.
- Billing and keeping accounting records (once paid plans exist): legal obligation (Article 6(1)(c) GDPR). [to be verified when paid plans are introduced.]
- Workspace content: the legal basis is determined by the Customer (the controller).

## 5. How long do we keep it?

- ventTask data tied to your Venture account: until you delete your account. On deletion, your name on tasks and comments is replaced by "Deleted user"; the content stays with the workspace.
- Membership of a workspace: if you are removed, your personal data tied to that workspace (such as the "My Day" list, saved views and follows) is deleted.
- Trash: 30 days (later 90 days on higher plans), then permanently deleted.
- Activity and audit log: 24 months.
- Notifications: 90 days.
- Import logs: 90 days.
- Asana token: only for the duration of the import run.
- AI assistant request log (without content): 13 months.
- Name and e-mail address of a public form submitter: 12 months.
- Browser notification subscription: until you sign out (for that device), turn it off or delete your account.
- Google Drive connection: until you disconnect it or delete your account; on disconnecting we also revoke the access at Google.
- Deleted workspace: can still be exported for 30 days, then permanently deleted, together with the stored files.
- Outgoing webhooks: the data sent for 7 days, the delivery log (no content) for 30 days.
- Daily database backups: 30 days, in storage protected against modification and deletion (object lock); backups are used only for restoration.
- Accounting records (with paid plans): for the period required by accounting law. [to be verified when paid plans are introduced.]

## 6. To whom do we disclose data, and who helps us run the service?

We never sell personal data and never use it for advertising. We disclose data to authorities only where the law requires it.

- Other members of the workspace: within the workspace they see your name, initials and work, according to their permissions.
- The Constant Company, LLC (Vultr): servers and database, in the European Union. [to be verified: exact region.]
- Wasabi Technologies LLC: file and backup storage in the European Union. [to be verified: exact region.]
- Venture CO Group Kft.'s own services: ventSSO (sign-in), ventMail (sending e-mails), ventSec (malware scanning of uploaded files), ventCookie (cookie consent). They are operated by the same company, so they are not separate recipients. ventMail's hosting provider: OVH, in the European Union. [to be verified]

- Anthropic, PBC (United States): processing AI assistant requests (Claude), only in workspaces where the assistant is turned on. Under the terms agreed with it, it may not use the data it receives to train its models. [to be verified: contractual training exclusion, Anthropic's retention period and processing location.]

The search engine (Meilisearch) and the real-time server (Laravel Reverb) run on our own servers; they are not external providers.

Not our processors, but connected to the service by your own choice: Google (if you connect your Google account; Google's own terms apply to that account, and we send it no workspace content), and your browser's push service (for example Google, Mozilla, Apple, Microsoft), through which only a signal without content passes. Nor is the external system a workspace owner or admin sets up as a webhook endpoint our processor: we send data there on the Customer's instruction and responsibility (section 3, "Outgoing webhooks").

## 7. Transfers outside the EU

Data is stored in the European Union. Vultr and Wasabi are US companies; if access by the parent company qualifies as a transfer, it is safeguarded by the EU–US Data Privacy Framework and/or the European Commission's standard contractual clauses (SCC). [to be verified]

When the AI assistant is used, the data described in section 3 may go to Anthropic, in the United States. This is safeguarded by the European Commission's standard contractual clauses (SCC) and/or the EU–US Data Privacy Framework. [to be verified: mechanism and processing location.]

## 8. How do we protect data?

- Encrypted connections (HTTPS, TLS) everywhere.
- Workspace data is separated at database level; for another workspace's data the system answers "not found".
- Private projects and tasks are visible only to authorised people.
- Uploaded files are scanned for malware.
- Encrypted backups every day, with a restore test every week.

Section 6 of the data processing agreement describes the measures in detail.

## 9. Cookies

We use only strictly necessary cookies (session, CSRF protection, language), plus those you accept in the ventCookie consent banner. We use no tracking or advertising cookies.

## 10. What are your rights?

- Access: you can ask what data we process about you and request a copy.
- Rectification: you can change your name and e-mail address in your Venture account, and your language and time zone in ventTask.
- Erasure: by deleting your Venture account; requests concerning workspace content are forwarded to the Customer.
- Restriction and objection: you can object to processing based on legitimate interest.
- Data portability: you can request your data in a machine-readable format; workspace data can be exported.

Send requests to support@ventureco.app; we reply within one month at the latest. Under Article 12 GDPR we may extend this by a further two months where justified; we will tell you if we do.

## 11. Complaints and remedies

If you believe we have infringed your data protection rights, please write to us first. You may lodge a complaint with the Hungarian National Authority for Data Protection and Freedom of Information (NAIH; 1055 Budapest, Falk Miksa utca 9–11.; www.naih.hu), and you may also go to court; you can bring proceedings before the regional court of your place of residence or stay.

## 12. Changes to this notice

We notify you of material changes to this notice in advance, by e-mail and in the interface. Earlier versions remain available.
