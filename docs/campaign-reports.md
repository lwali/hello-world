# Campaign reports

The campaign reports are under **Campaign reports** in the menu (`/campaigns`), and are linked from the Reports list and from each campaign on the Pledges screen. They say how far a pledge campaign (a building project, Ingathering, a special project) has come against its goal. The database side is part 45 (`database/sql/045_campaign_reports.sql`), described in `database/sql/README.md`.

## How it works

- **Nothing new to enter.** Campaigns and pledges are kept on the Pledges screen as before, and gifts are receipted at the desk. The reports only read them.
- **What counts as received.** Every receipt line that names one of the campaign's pledges, and the giving the campaign is receipted under with no pledge named, received between the campaign's start and end dates. Voided receipts are left out. A gift shows on the day it is receipted, not on the Sabbath it is reported on.
- **Every campaign on one line.** Goal, pledged, received, still expected on pledges, and the share of the goal reached, today or as it stood on an earlier day.
- **One campaign.** Where it stands against the goal (and how much of the goal no pledge covers yet), how many pledges are paid in full, part paid, not started or past their date, month by month, pledge by pledge with the last gift, and the giving without a pledge by giver.
- **Who.** Those who read the books (`ledger.view`: Treasurer, Assistant Treasurer, Pastor / Elder, Auditor, Administrator) or keep pledges (`pledges.manage`). The names of pledgers and givers are shown only to a user who may see receipts (`receipts.view`) or keeps pledges; anyone else gets the totals.
- **Files.** Both reports download as Excel and PDF.
- **One giving per campaign.** Two campaigns that are receipted under the same giving and run at the same time would both count that giving's gifts without a pledge. Give a campaign its own giving (Church settings, giving categories) to keep them apart.

## What is not built (to consider for a future version)

- A target per member or per group set by the church (for Ingathering, a goal for each Sabbath School class), with the group's members' gifts counted towards it.
- Recording a household's or a group's pledge on the Pledges screen (the database allows it; the screen records a person's pledge only).
- Reminders by SMS or WhatsApp to pledgers who are behind or past their date.
- What a campaign has spent beside what it raised (the project's payments against its fund).
- A pledge given in instalments shown against the dates each instalment was due.
