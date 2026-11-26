# Demo Guide — Muscat Horizon Travel & Tours

Welcome! This guide walks you through our **Travel Agency Management & Accounting** system using a
demo agency, *Muscat Horizon Travel & Tours*, filled with a month of sample bookings, invoices,
payments and expenses. Explore freely — it is a safe demo, nothing here is real.

---

## 1. How to sign in

1. Open **https://travel.heavens.co.in/app/**
2. Enter one of the demo emails below and the password **`Demo@12345`**
3. You go straight to the demo agency's dashboard.

Each login shows the system from the point of view of a different team member:

| Sign in as | Email | Role in the agency |
|---|---|---|
| **Khalid** — Owner | `admin@horizon.demo` | Sees and controls everything: team, settings, approvals |
| **Aisha** — Manager | `manager@horizon.demo` | Runs daily operations and follows the numbers |
| **Salim** — Booking staff | `booking@horizon.demo` | Customers, flight tickets, hotels, visas, tours, invoices |
| **Fatma** — Accountant | `accountant@horizon.demo` | Approves entries, supplier bills, expenses, financial reports |
| **Rashid** — Cashier | `cashier@horizon.demo` | Collects customer payments and records day-to-day expenses |
| **Maryam** — Auditor | `auditor@horizon.demo` | Can view and export everything, but cannot change anything |

> **Tip:** open two browser windows (one normal, one private) and sign in as two people — for example
> Salim creates an invoice while Fatma approves it. You'll see how the team works together.

To switch the screens to **Arabic**, click your initials (top right) and choose **العربية**.

---

## 2. What the system does — at a glance

```
 Customer enquiry ─▶ Booking & tickets ─▶ Invoice ─▶ Payment received ─▶ Accountant approves ─▶ Reports
                          │                                                      ▲
                          └──▶ Supplier bill ─▶ Payment to supplier ─────────────┘
```

| Area | What you can do |
|---|---|
| **Customers** | Keep individual and company customers, their travellers and passport details, credit limits |
| **Flight tickets** | Bookings with several passengers and tickets, flight details, cancellations, date changes, refunds |
| **Travel services** | Hotels, visas (with document checklist and status), tours, holiday packages, insurance, transfers |
| **Billing** | Quotations, tax invoices (VAT), credit notes, receipts, partial payments, customer statements, PDF invoices |
| **Suppliers** | Supplier bills, payments, what you owe and when it is due |
| **Expenses** | Rent, salaries, utilities and other costs, with receipts, approvals and monthly repeating expenses |
| **Accounting** | Approval of entries, cash and bank books, ledgers, profit & loss, balance sheet — all automatic |
| **Control** | Each person sees only what their role allows; every change is recorded |

---

## 3. Meet the demo agency

Muscat Horizon is a mid-size agency in Muscat. In the demo you'll find:

- **Customers** — families such as *Ahmed Al Farsi* and *Sara Al Hashmi*, and company accounts:
  *OQ Energy Services* (buys on credit), *National Finance Bank* (has gone over its credit limit) and
  *Muscat International School* (credit on hold for late payments).
- **Flights** — a family trip to Dubai, a business trip to London, a **cancelled** ticket, a ticket
  whose travel date was **changed**, and a **dummy ticket** for a visa application.
- **Travel services** — a confirmed hotel in Dubai, a UAE visa being processed, a team retreat in
  Salalah, a holiday to Istanbul, travel insurance and an airport transfer.
- **Money** — invoices that are paid, partly paid, due soon and **overdue**; cash, card and bank
  payments; supplier bills; office rent, salaries and other expenses.
- **Waiting for approval** — a few entries are waiting for the accountant, so you can try approving them.

---

## 4. Guided tours

### Tour A — A day at the booking desk *(sign in as Salim, booking staff)*

1. **Dashboard** — today's bookings, tickets this month, upcoming departures and recent bookings.
2. Go to **Bookings** and open the booking **HZN1A2** (Ahmed Al Farsi's family trip):
   - **Passengers** — two travellers; the first was picked from the customer's saved travellers.
   - **Tickets** — each ticket with its route, selling price, cost and profit.
   - On the right, **Profitability** shows the profit on the whole booking and how much is not yet invoiced.
3. Open booking **HZN5E6** — the ticket was **cancelled**. The history shows the airline penalty and
   the cancellation fee charged to the customer.
4. Open booking **HZN7G8** — the travel date was **changed**: a new ticket replaced the old one and the
   change fee is recorded.
5. **Try it yourself:** click **New booking** → choose a customer → add a passenger → **Add ticket**
   (search the airline and airports, enter the flights, cost and selling price). The profit appears instantly.
6. Open **Visas → VIS-00001** — the document checklist and the visa progress
   (submitted → in process → approved → collected).

### Tour B — Billing a customer *(still as Salim)*

1. Go to **Invoices → New tax invoice** and choose a customer.
2. Under **Add booking items** you'll see everything not yet billed for that customer — tickets,
   hotel, visa, fees. Tick them and they become invoice lines automatically. Choose VAT per line.
3. Save, then **Issue** — the invoice gets its number (for example *INV-00008*) and can be downloaded as a **PDF**.
4. Look at invoice **INV-00006** — it has been issued and is now **waiting for the accountant's approval**
   before it goes into the accounts.

### Tour C — Collecting payments *(sign in as Rashid, cashier)*

1. Go to **Receipts → New receipt**, choose the customer and enter the amount received.
2. One payment can be **split across several invoices**, or pay part of one. Anything left over is
   kept as an advance for the customer (see Sara Al Hashmi's advance).
3. Payment methods: cash, bank transfer, card, cheque and online.
4. Go to **Expenses → New expense** to record a bill (for example fuel or stationery), attach the
   receipt, save, then click **Submit for verification**.

### Tour D — The accountant's day *(sign in as Fatma, accountant)* ★

1. **Dashboard** — cash and bank balances, today's income, profit this month, what you owe suppliers,
   credit sales this month and **entries waiting for approval**.
2. Click the **bell** (top right) — reminders for overdue invoices, payments due soon, supplier bills
   due, customers over their credit limit and entries to approve. Click any reminder to open it.
3. Go to **Accounting → Verification** — the approval list:
   - Open **INV-00006** — it shows exactly how the invoice will be recorded in the accounts.
     Click **Approve & post**. *(Or **Reject** with a reason — the person who created it will see why.)*
   - Approve the **receipt** recorded by the cashier.
   - Nobody can approve their own work: Fatma cannot approve the item she created herself —
     the owner (Khalid) does that.
4. Go to **Expenses** and approve the **fuel** expense submitted by the cashier.
5. Explore the books: **Day Book, Cash Book, Bank Book, General Ledger**, and each **Customer Ledger**
   and **Supplier Ledger**.
6. Reports: **Profit and loss**, **Balance sheet**, **Trial balance**, **Daily** and **Monthly income
   and expense**. Each can be **printed** or **exported** to Excel, PDF or CSV.
7. **Credit ageing** — who owes you money and for how long (*not due, 1–7, 8–15, 16–30, over 30 days*).
8. **Supplier bills** — bill *BILL-00003* is due soon: click **Pay** to record the payment.

### Tour E — The owner's view *(sign in as Khalid, owner)*

1. **Dashboard** — operations, sales and finances on one screen.
2. **Verification** — approve the credit request Fatma raised for *National Finance Bank*.
3. **Staff** — the six team members and their roles; **Roles & permissions** — decide exactly what each
   role may see and do.
4. **Configuration** (bottom of the menu) — company details printed on invoices (VAT number, address), invoice numbering,
   VAT rates, exchange rates, expense categories, and which modules are switched on.

### Tour F — Manager and Auditor

- **Aisha (manager)** runs operations and sees all the finances, but approvals and company settings are
  reserved for the owner and accountant.
- **Maryam (auditor)** can open and export every record and report, but sees no buttons to create,
  change or approve anything.

---

## 5. Things worth trying

| Try this | What you'll see |
|---|---|
| Invoice *National Finance Bank* as Salim | The system stops it — the customer is over its credit limit. Only the accountant can allow it, with a written reason |
| Invoice *Muscat International School* | Blocked — the account is on hold for late payment |
| Cancel a ticket | Enter the airline penalty and your fee; both are tracked and the fee can be invoiced |
| Pay a supplier | One payment can settle several bills; the rest stays as an advance |
| Change an approved invoice | Not possible — approved records are never edited. Corrections are made with a credit note or a reversal, so the history stays complete |
| Export the Profit & Loss to Excel | A ready-to-use spreadsheet of the month |
| Switch to Arabic | The whole system turns right-to-left in Arabic |

---

## 6. Good to know

- **Currency:** Omani Rial (OMR) with 3 decimals; other currencies are converted at the exchange rate you record.
- **VAT:** 5% where applicable, shown on invoices and tracked in the accounts.
- **Approvals:** financial entries are checked by a second person before they reach the accounts.
- **Security:** each person sees only what their role allows, and every change is recorded with who
  made it and when.
- **Demo data:** the demo may be reset from time to time, so your changes may not be kept.

**Questions or a walkthrough?** Contact our team — we'll be happy to show you around.
