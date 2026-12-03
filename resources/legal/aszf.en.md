# ventTask — Terms of Service

> DRAFT — requires legal review before publication.

Effective: [date of publication]

Last amended: 2 December 2026 (AI: subtask breakdown and task summary; public board link; outgoing webhooks); before that 30 November 2026 (AI assistant, public forms, Google Drive, browser notifications, task from e-mail)

## 1. The parties and the scope of this document

These Terms of Service (the "Terms") govern the use of the ventTask task and project management service (task.ventureco.app).

- Service provider: Venture CO Group Kft. (registered office: 1036 Budapest, Pacsirtamező utca 65. VI. em. 4. ajtó, Hungary; company registration number: 01 09 437392; tax number: 32687062-1-41; e-mail: support@ventureco.app; "ventTask" or "we").
- Customer: the organisation (company, sole trader or other business entity) that creates and runs a workspace in ventTask.
- User: every natural person who uses ventTask with their Venture account, whether they create a workspace or join one by invitation ("you").

You accept the Terms when you first sign in. If you create a workspace, you accept them on behalf of the Customer and declare that you are authorised to do so. We log the acceptance (who accepted which version, and when). Every version of the Terms is public and can be downloaded free of charge.

The Data Processing Agreement (the "DPA") is an inseparable annex of the Terms and is accepted together with them. The Privacy Notice describes how we process personal data.

ventTask is made for businesses. [to be verified: if private individuals (consumers) can also sign up, consumer-protection provisions (pre-contract information, right of withdrawal, fairness of terms) must be added.]

The language of the contract is Hungarian. This English translation is for information only; in case of any discrepancy the Hungarian text prevails.

## 2. The service

ventTask is an online task and project management service. Its main features:

- managing workspaces, projects and tasks;
- comments, file attachments, labels and custom fields;
- notifications and search;
- importing data from Asana, and exporting data;
- public forms whose submissions become tasks;
- a public, read-only link that shows a project's board without signing in (see below);
- integrations: calendar feed, task from e-mail, Google Drive links, browser notifications;
- an AI assistant the Customer can turn on (see below);
- the interface is available in five languages (English, Hungarian, German, Russian, Spanish).

ventTask processes your content with artificial intelligence only if the Customer turns on the AI assistant. ventTask shows no advertising and does not sell data.

### The AI assistant

- The Customer (through the workspace owner or an admin) can turn on the Claude AI assistant for the workspace. It is off by default and can be turned off at any time. A monthly request quota applies.
- Based on a user's request (prompt), the assistant proposes a plan for creating or changing projects, sections and tasks. Nothing is saved until the user explicitly clicks "Apply"; the changes are then made in the user's name, under the user's permissions, can be undone for a short time, and are marked as AI-made in the task's activity.
- On an open task the assistant can also propose up to 20 subtasks ("Break down into subtasks") and write a summary of the task ("Summarize"). The subtasks are created only when the user clicks "Apply", and can be undone for a short time. A summary writes nothing: it goes somewhere only if the user inserts it as a comment in their own name with "Insert as comment" (marked "AI-assisted"), or copies it.
- A proposal or a summary may be wrong or incomplete. The user decides whether to apply or insert it and should check it first.
- By turning it on, the Customer instructs that the request and minimised workspace data be processed by Anthropic, PBC as a sub-processor. Exactly what is sent and what is not, and what we store and for how long, is set out in the DPA and the Privacy Notice. Under the terms agreed with it, Anthropic may not use the data to train its models.

### The public board link

- A project admin (and the workspace owner or an admin) can turn on a public, read-only link for the project. Anyone who has the link can view the project's board without signing in; they cannot change anything on it and get no access to the workspace.
- The public page shows the workspace and project names, the section names, the task titles and whether each task is done, and only what the admin turns on separately: the assignees' initials (never their names or e-mail addresses), due dates and labels. It never shows task descriptions, comments, files, custom fields, subtasks or private tasks.
- A private project cannot have a public link. If a project is made private, its public link ends at once and for good. The link of an archived or trashed project does not open until the project is restored.
- The workspace owner or an admin can turn off all public board links in the workspace at once; none of them opens then, and no new one can be made.
- The admin can regenerate the link (the old link stops at once) or turn it off at any time. We do not offer the public page to search engines for indexing, and the page sends no referrer when a visitor moves on from it.
- The Customer is responsible for sharing the link and for the content shown on the board being fit to make public (section 7).

### Outgoing webhooks

- A workspace owner or admin can set up a webhook endpoint: for the events they choose (a task created, updated, completed or deleted; a new comment; a project created or updated; a new member), ventTask sends a signed notice to an `https://` address they give. Only owners and admins see and manage endpoints.
- What leaves: the event's type and time, the workspace's identifier, and the data of the event in the shape of ventTask's public API (`/v1`) — for example a task's title, description, due date and assignees, a comment's text and author, a new member's name and role. Only what the person who set up the endpoint can see in the workspace is sent; if another admin changes the endpoint or turns it back on, their access counts from then on. Nothing is sent while an import runs.
- Every request is signed with the endpoint's secret key (HMAC-SHA256), so the receiver can check that it came from us; when the key is replaced, both signatures are sent for 24 hours. The key is stored encrypted and shown only once, when it is created or replaced.
- Delivery: if the endpoint does not answer with success, we retry up to 8 times over about a day; after 3 days of failures in a row the endpoint is switched off and the person who set it up is told. An endpoint is also switched off when the person who set it up is no longer an admin or a member. The data sent is kept for 7 days for resending, the delivery log for 30 days.
- For security, we send only to public internet addresses (on port 443 or 8443) and follow no redirects.
- The Customer is responsible for what the system behind the endpoint does with the data (section 7).

## 3. Registration and sign-in

- You can sign in to ventTask only with your Venture account (ventSSO). The Venture account is also operated by Venture CO Group Kft.; its own terms apply to it.
- ventTask never receives or stores passwords.
- You keep your sign-in credentials secret and are responsible for actions taken in your account. If you suspect unauthorised access, tell us immediately at support@ventureco.app.

## 4. Workspaces and roles

The Customer's data lives inside its workspace; workspaces are separated from each other. Within a workspace there are the following roles:

- Owner: has full control over the workspace, including deleting it.
- Admin: manages members and workspace settings.
- Member: works in the projects and on the tasks available to them.
- Guest: sees only what has been explicitly shared with them.

A private project or private task is visible, even within the workspace, only to those authorised to see it.

The Customer (through the owner and admins) decides whom to invite, in which role, and whom to remove. If a member is removed from a workspace, their personal settings tied to that workspace (such as the "My Day" list, saved views and follows) are deleted; the content they created stays with the workspace.

## 5. Fees

- At launch ventTask is free, with every feature available.
- We may introduce paid plans later. We will announce this at least 30 days in advance, by e-mail and in the interface. A paid plan starts only after the fee has been communicated in advance and you have expressly chosen it.
- Moving to a plan or exceeding a plan limit never deletes data and never locks anyone out of their own data: data above the limit becomes read-only and can still be viewed and exported.
- [to be verified: the pricing, billing and cancellation terms of paid plans must be drafted when billing is introduced; payments will be handled by ventPay.]

## 6. Acceptable use

You may not use ventTask:

- to store or distribute unlawful content, including content that infringes the rights of others (for example their copyright or personal data);
- to upload or distribute malicious code (viruses, malware);
- to attempt unauthorised access to other workspaces' or users' data, or to circumvent security measures;
- to disrupt or overload the service (for example with automated mass requests);
- to send unsolicited messages (spam), for example through invitations.

## 7. The Customer's content

- The content stored in the workspace (tasks, comments, files, custom fields and other data) remains the Customer's.
- For the term of the contract you grant ventTask a non-exclusive, royalty-free right to use the content solely to provide the service (storage, display, search, notifications, export).
- The Customer is responsible for holding the necessary rights to the uploaded content and for that content not being unlawful.
- Uploaded files are scanned for malware; downloads are always delivered as files (attachments).
- Public forms: the Customer is the controller of the data submitted through a form. The public page refers to the Privacy Notice; the Customer is responsible for the form asking only for the data it needs, and for the processing having a legal basis.
- Public board link: the Customer (the project admin) decides whether to share the link and is responsible for the content shown on the board — the task titles and, if turned on, the assignees' initials, due dates and labels — being fit to make public. In a small team even initials can identify someone; this is worth weighing before turning on assignees.
- Outgoing webhook: the Customer (the workspace owner or an admin) decides which external system of its choice receives the workspace's data; the Customer is the controller of the data passed on to such third parties, and is responsible for a legal basis for passing it on and for the receiving system protecting it properly.

## 8. Data processing

- For the content of a workspace (tasks, comments, files and member data within the workspace) the Customer is the controller; ventTask processes it on the Customer's behalf, as a processor, under the DPA.
- For your Venture account data and the service's own operational data (logs, security, and later billing) Venture CO Group Kft. is the controller; the Privacy Notice covers this.

## 9. Availability and maintenance

- We operate ventTask with the care that can be expected of us, but during the free period we make no availability commitment (SLA) and do not guarantee uninterrupted operation.
- We announce planned maintenance in advance, in the interface or by e-mail.
- An encrypted backup of the data is made every day.

## 10. Suspension

- We suspend access only for a serious breach of the Terms (for example use prohibited in section 6, or endangering security), or where law or an authority's decision requires it.
- We notify you of a suspension by e-mail, with the reasons, and you can file a complaint against it (section 15).
- A suspension never deletes data.

## 11. Termination and data export

- The contract is concluded for an indefinite period.
- You may terminate it at any time without giving reasons: the workspace owner can delete the workspace (after confirmation), and you can stop using the service by deleting your Venture account or by e-mail to support@ventureco.app.
- Workspace data can be exported at any time.
- After a workspace is deleted, its data can still be exported for 30 days; after that we delete it permanently, together with the stored files. Data is removed from the daily backups when their 30-day retention period ends.
- If you delete your Venture account, your name on tasks and comments is replaced by "Deleted user"; the content stays with the workspace.
- ventTask may terminate the contract with at least 30 days' notice, giving reasons; with immediate effect only for a repeated or serious breach of the Terms, or where law requires it. Even then the export remains available for the 30 days described above.

## 12. Liability

- We provide ventTask "as is", with the care that can be expected of us. To the maximum extent permitted by Hungarian law we are not liable for indirect damage, lost profit, or content uploaded by the Customer or users.
- We are not liable for failures of systems outside the service (for example Asana or your internet connection).
- We do not exclude or limit our liability for breaches of contract caused intentionally or by gross negligence, or for breaches causing harm to life, physical integrity or health (section 6:152 of the Hungarian Civil Code).
- [to be verified: a monetary cap on liability when paid plans are introduced.]

## 13. Intellectual property

The ventTask software, its look and its brand belong to Venture CO Group Kft. Using the service grants no right to copy, reverse-engineer or resell the software. Section 7 applies to the Customer's content.

## 14. Changes to the Terms

- We announce any change to the Terms (and the DPA) at least 30 days before it takes effect, by e-mail and in the interface: what changes and from when.
- If you do not accept the change, you may terminate the contract free of charge before it takes effect and export your data.
- We change the Terms at shorter notice only where law or an authority's decision requires it, or where it is needed to avert an immediate security threat; we state the reason in the announcement.

## 15. Complaints and contact

- Send questions and complaints (including complaints against a suspension) to support@ventureco.app. Filing a complaint is free; we investigate it and tell you our decision, with reasons, by e-mail.
- Postal address: 1036 Budapest, Pacsirtamező utca 65. VI. em. 4. ajtó, Hungary.
- For data protection matters you can reach our data protection contact person (Vezér Tamás Dániel) at support@ventureco.app.

## 16. Governing law and disputes

The contract is governed by Hungarian law. Hungarian courts have jurisdiction over disputes arising from the contract. [to be verified: the stipulation of the competent court.]
