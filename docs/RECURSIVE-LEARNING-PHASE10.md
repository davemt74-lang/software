# Cross-specialist learning

Open **Agent Chat → Main Feed → Specialists → Improvements → Strategy library** with the owner account. The agent must have learning enabled on its private Main Feed. This release uses the existing personal settings table. Run **Admin → Database Upgrade** after extracting a full Cloud package.

## Try a method

1. Approve a successful project strategy for routine or unfamiliar projects in Improvements, or share a kept response preference with a measured gain from the original specialist. The library rechecks current access and source evidence. If nothing qualifies the library starts empty.
2. Choose **Save method** to see eligible specialists. Expand **Preview adaptation** to compare each specialist's current approach with the proposed instruction. Role fit and verified requests for a style affect the order. The library uses a fixed set of field categories, timing allowances, preparation rules and response preferences. Project names, contacts, attachments and answer text stay out of the library.
3. Choose one to three recipients and approve their trials together. For example, Tasks & Lists can make a checklist while Planning & Scheduling flags missing dates for the checklist. Operator can draft only the remaining questions if available. This coordinates the work through instructions in each specialist's replies. It does not route calls, share transcripts, create assignments or send a draft.
4. Use **Try in Chat** to prepare a request, review it, then send it yourself. Project methods require an explicit prefix such as “Planning & Scheduling: Routine project. ” followed by a request. Response preferences apply to matching private Chat requests. Local activity preferences, active trials, corrections and tool results take precedence.
5. Return to the library to **Read reply** and rate it. Each specialist has a separate baseline and approval. **Review evidence** shows helpful counts, wins, losses, ties and the range for B wins. Choose **Approve strategy**, continue testing while eligible, or **Stop and restore**.

## How the comparison works

Each pair contains the original A and adapted B in random order. Only verified, rated replies advance the test. Ties count in the denominator. B needs at least six complete pairs and a lower 95% Wilson bound above 50% to qualify for owner review. Each comparison admits up to twelve pairs over fourteen days. The range describes this sample. Owner selection, different questions and repeated review can affect the result. Helpful ratings do not establish that real assignments improved.

Two consecutive negative B ratings restore the previous approach for that specialist, including after adoption. The latest eight post-approval ratings are tracked separately. Changed or missing rated evidence suspends use. One recipient can hold only one comparison at a time. A recipient cannot pass a borrowed preference onward. Approval is atomic across a selected batch. At most ten comparisons and 32 saved methods can be held per owner and agent.

Removing a method ends all its comparisons. Withdrawing a shared response preference ends its transfers. Clearing the library removes the saved references, dismissals and comparison ratings. Original learning and existing Chat messages remain under their own controls.

## Reports and verification

Optional Main Feed reports use the existing Improvements switch, proactive-role checks, deduplication and shared daily limit. They show the method, specialist, helpful rates, change when balanced, confidence and next step. Reports never start conversations.

Run these checks from the repository root against an isolated test database. The MariaDB run also tests delivery through the actual worker. Browser tests use fixture conversations and simulated model replies.

```sh
php tests/phone-work-v1.php --learning --decisions --strategies
node tests/phone-project-decisions-browser-v1.mjs --strategies
VP3_REPLY_WEBKIT=1 node tests/phone-project-decisions-browser-v1.mjs --strategies
php tests/agent-education-order-v1.php
php tests/upgrade-database-connection.php
```

The strategy test prints ten named acceptance checks for each of six features. Their scores measure automated coverage of these behaviors. Physical devices and live accounts require separate verification.
