# Company accounts: design note

An account is a row in `companies`, plus an optional row in `accounts` holding its salesperson, next step and date.

- **What is listed:** companies with a lead, form, call or a chat that left details, or that have been given a salesperson or next step. Networks and ignored companies are left out. Companies that only visited stay on the Companies screen.
- **Joining:** sets `main_id` on the joined company and changes nothing else. Reads gather the main record and everything pointing at it, so clearing `main_id` undoes a join completely. A joined record that had others joined to it takes them with it.
- **Duplicates:** suggested when two accounts share a web domain (free email domains excluded) or a name once case, punctuation and legal endings are removed. A person always decides. "Not the same" is kept in `account_pairs` and is not suggested again. Registered numbers are not compared, because the plugin does not store them.
- **Salesperson:** a new lead goes to the company's own salesperson before whoever covers the postcode, or to their cover while they are away. Leads whose company match still needs checking are not redirected. Naming a salesperson passes them open leads that have nobody; leads somebody already has stay put.
- **Salesperson and next step after a join:** the main record's own values win. Where it has none, the joined record's are used.
- **History:** read when asked for from visits, forms, chats, calls, leads, saved baskets and orders, and never copied, so retention periods and erasure requests apply as before. Visits count towards a company only when the match is likely or confirmed. Baskets and orders are found by the email addresses of the account's contacts.
- **Who sees it:** managers see every account. A salesperson sees the history of their own leads, and the name and next step of their own companies.
