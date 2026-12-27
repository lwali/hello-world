# Fixed assets

The fixed asset register is under **Fixed assets** in the menu (`/assets`). It says what the church owns, what it cost, where it is and who looks after it. The database side is part 44 (`database/sql/044_fixed_assets_screens.sql`), described in `database/sql/README.md`.

## How it works

- **A list beside the books.** The register posts nothing to the ledger. What is bought stays an expense of the fund that paid, and money from a sale is received at the desk like any other income.
- **Who.** The Treasurer adds and changes assets (`assets.manage`). The Pastor / Elder, Auditor and Administrator read the register (`assets.view`); the Assistant Treasurer does not (part 59). Either permission can be ticked for another role under Users and roles.
- **An asset.** A tag number (given as FA-0001, FA-0002 and so on unless one is typed), a quantity for like items kept as one line, a category, place, department, the person who looks after it, how it came, cost, and the fund and paid voucher behind it.
- **Book value.** The cost written down evenly, month by month, over the useful life: the asset's own, else its category's. Land keeps its cost. The church changes the useful lives under Asset categories.
- **Over the years.** On the asset's page: record a check (found or not, condition, place), send it for repair, record it as lost, or dispose of it (sold, given away, scrapped). A check is never changed. An asset is deleted only on the day it was entered; after that it stays in the register with its history.
- **Files.** The whole register downloads as Excel and PDF, as it stands today or as it stood on an earlier day.

## What is not built (to consider for a future version)

Lwali's decision on 13 December 2026: put these down for future versions of the platform.

- Photos or documents of an asset (a receipt, a title deed).
- Printing tag labels to stick on the assets.
- Counting many assets on one page, for the yearly check.
- Loading an existing register from a spreadsheet.
- Posting assets and depreciation to the ledger (account 1500 "Fixed assets" stays unused).
