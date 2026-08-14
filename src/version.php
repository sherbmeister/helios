<?php

declare(strict_types=1);

function version_number_for_addition(int $additionCount): string
{
    $additionCount = max(0, $additionCount);
    $minor = intdiv($additionCount, 50);
    $patch = $additionCount % 50;

    return '1.' . $minor . ($patch > 0 ? '.' . $patch : '');
}

function version_log(): array
{
    static $numberedEntries = null;

    if ($numberedEntries !== null) {
        return $numberedEntries;
    }

    $entries = [
        ['date' => '2026-06-28', 'title' => 'Registration and secure sign-in', 'description' => 'Added account registration and secure password-based sign-in.'],
        ['date' => '2026-06-28', 'title' => 'Login rate limiting', 'description' => 'Added protection against repeated failed sign-in attempts.'],
        ['date' => '2026-06-28', 'title' => 'Human verification challenge', 'description' => 'Added a verification challenge to protect authentication forms.'],
        ['date' => '2026-06-28', 'title' => 'Mandatory email confirmation', 'description' => 'Added email verification before a new account can be used.'],
        ['date' => '2026-06-28', 'title' => 'Authenticator two-factor authentication', 'description' => 'Added time-based authenticator codes for stronger account security.'],
        ['date' => '2026-06-28', 'title' => 'One-time recovery codes', 'description' => 'Added recovery codes for accounts protected by two-factor authentication.'],
        ['date' => '2026-06-28', 'title' => 'Isolated database per user', 'description' => 'Separated each user’s financial records into an isolated database.'],
        ['date' => '2026-06-28', 'title' => 'Security audit history', 'description' => 'Added an audit trail for important account and security activity.'],
        ['date' => '2026-06-28', 'title' => 'Role-based administration', 'description' => 'Added administrator controls and role-aware access.'],
        ['date' => '2026-06-28', 'title' => 'Account disabling', 'description' => 'Added the ability for administrators to disable user accounts.'],
        ['date' => '2026-06-28', 'title' => 'Profile settings', 'description' => 'Added editable profile and account preferences.'],
        ['date' => '2026-06-28', 'title' => 'Private profile pictures', 'description' => 'Added private profile picture uploads and display.'],
        ['date' => '2026-06-28', 'title' => 'Password management', 'description' => 'Added secure password changes from account settings.'],
        ['date' => '2026-06-28', 'title' => 'Expense management', 'description' => 'Added creation, editing and deletion of expenses.'],
        ['date' => '2026-06-28', 'title' => 'Expense categories', 'description' => 'Added organised categories for expense tracking.'],
        ['date' => '2026-06-28', 'title' => 'Private receipt uploads', 'description' => 'Added protected receipt attachments for expenses.'],
        ['date' => '2026-06-28', 'title' => 'Expense search and filtering', 'description' => 'Added search and filters for finding expense records quickly.'],
        ['date' => '2026-06-28', 'title' => 'Rich expense metadata', 'description' => 'Added merchants, notes, payment methods and transaction dates.'],
        ['date' => '2026-06-28', 'title' => 'Category budgets', 'description' => 'Added monthly spending limits for individual categories.'],
        ['date' => '2026-06-28', 'title' => 'Dashboard overview', 'description' => 'Added headline spending figures and recent financial activity.'],
        ['date' => '2026-06-28', 'title' => 'Category spending breakdown', 'description' => 'Added visual reporting of spending by category.'],
        ['date' => '2026-06-28', 'title' => 'Date-range reports', 'description' => 'Added financial reports for custom periods.'],
        ['date' => '2026-06-28', 'title' => 'CSV report export', 'description' => 'Added downloadable CSV exports for financial reports.'],
        ['date' => '2026-06-28', 'title' => 'Request and data security', 'description' => 'Added request validation, security headers, encryption and prepared database queries.'],
        ['date' => '2026-06-29', 'title' => 'Income ledger', 'description' => 'Added income entries with sources, dates and notes.'],
        ['date' => '2026-06-29', 'title' => 'Monthly income statistics', 'description' => 'Added monthly income totals and comparisons.'],
        ['date' => '2026-06-29', 'title' => 'Income minus spending summary', 'description' => 'Added the current month’s income after expenses.'],
        ['date' => '2026-06-29', 'title' => 'Savings account tracking', 'description' => 'Added balances and activity for multiple savings accounts.'],
        ['date' => '2026-06-29', 'title' => 'Investment account tracking', 'description' => 'Added balances and activity for multiple investment accounts.'],
        ['date' => '2026-06-29', 'title' => 'Asset activity ledger', 'description' => 'Added deposits, withdrawals, gains and losses for assets.'],
        ['date' => '2026-06-29', 'title' => 'Investment gains and losses', 'description' => 'Added investment performance tracking over time.'],
        ['date' => '2026-06-29', 'title' => 'Total assets', 'description' => 'Added a combined total for savings and investments.'],
        ['date' => '2026-06-29', 'title' => 'Asset allocation reports', 'description' => 'Added reports showing how assets are distributed across accounts.'],
        ['date' => '2026-06-29', 'title' => 'Loans given', 'description' => 'Added tracking for money lent to other people.'],
        ['date' => '2026-06-29', 'title' => 'Loans taken', 'description' => 'Added tracking for money borrowed from other people or providers.'],
        ['date' => '2026-06-29', 'title' => 'Loan repayment ledger', 'description' => 'Added repayment history and outstanding loan balances.'],
        ['date' => '2026-06-29', 'title' => 'Automatic loan cost expenses', 'description' => 'Added optional expense records when loan repayments include a cost.'],
        ['date' => '2026-06-29', 'title' => 'Loan write-offs', 'description' => 'Added a way to close balances that will no longer be repaid.'],
        ['date' => '2026-06-29', 'title' => 'Loan receivables in total assets', 'description' => 'Included money owed to the user in the total-assets calculation.'],
        ['date' => '2026-06-29', 'title' => 'Fund expenses from borrowed loans', 'description' => 'Added an option to assign an expense to a loan that was taken.'],
        ['date' => '2026-06-29', 'title' => 'Linked loan balance reconciliation', 'description' => 'Added automatic loan balance updates when linked expenses are recorded.'],
        ['date' => '2026-06-29', 'title' => 'HeliosTracker brand identity', 'description' => 'Renamed the product and applied the Helios-inspired identity.'],
        ['date' => '2026-06-29', 'title' => 'Helios logo, favicon and solar design system', 'description' => 'Added the Helios mark, favicon and matching interface styling.'],
        ['date' => '2026-06-30', 'title' => 'Financial account register', 'description' => 'Added bank, cash, credit and other financial accounts.'],
        ['date' => '2026-06-30', 'title' => 'Calculated account balances', 'description' => 'Added balances calculated from account transaction history.'],
        ['date' => '2026-06-30', 'title' => 'Account reconciliation', 'description' => 'Added reconciliation adjustments to match real account balances.'],
        ['date' => '2026-06-30', 'title' => 'Account-to-account transfers', 'description' => 'Added transfers between tracked financial accounts.'],
        ['date' => '2026-06-30', 'title' => 'Recurring expenses', 'description' => 'Added schedules for repeating expense transactions.'],
        ['date' => '2026-06-30', 'title' => 'Recurring income', 'description' => 'Added schedules for repeating income transactions.'],
        ['date' => '2026-06-30', 'title' => 'Automatic recurring transaction creation', 'description' => 'Added automatic posting of transactions when a schedule becomes due.'],
        ['date' => '2026-06-30', 'title' => 'Monthly recurring cash-flow forecast', 'description' => 'Added projected monthly income, spending and net cash flow.'],
        ['date' => '2026-06-30', 'title' => 'Automatic categorisation rules', 'description' => 'Added rules that categorise imported transactions by description.'],
        ['date' => '2026-06-30', 'title' => 'CSV bank statement import', 'description' => 'Added statement preview and import into financial accounts.'],
        ['date' => '2026-06-30', 'title' => 'Duplicate import protection', 'description' => 'Added transaction fingerprints to prevent duplicate statement imports.'],
        ['date' => '2026-06-30', 'title' => 'Sinking funds', 'description' => 'Added goal-based funds with targets, deadlines and contributions.'],
        ['date' => '2026-06-30', 'title' => 'Saved exchange rates', 'description' => 'Added stored exchange rates for currencies used by tracked accounts.'],
        ['date' => '2026-06-30', 'title' => 'Cross-currency valuation', 'description' => 'Added converted totals in the user’s reporting currency.'],
        ['date' => '2026-06-30', 'title' => 'Upcoming finance alerts', 'description' => 'Added alerts for due transactions, budget pressure and financial goals.'],
        ['date' => '2026-06-30', 'title' => 'Encrypted backup and restore', 'description' => 'Added encrypted account backups with safe preview and restore.'],
        ['date' => '2026-06-30', 'title' => 'Version history and sidebar badge', 'description' => 'Added a dated product log and a consistent current-version display.'],
        ['date' => '2026-06-30', 'title' => 'Mobile-friendly web interface', 'description' => 'Improved navigation, forms, tables, cards and touch controls for phone screens.'],
        ['date' => '2026-07-09', 'title' => 'Monthly and yearly report picker', 'description' => 'Added quick report selection for individual months and years.'],
        ['date' => '2026-07-09', 'title' => 'Account-linked recurring expenses', 'description' => 'Improved recurring expense schedules so generated payments can link to tracked accounts.'],
        ['date' => '2026-07-09', 'title' => 'Richer report charts', 'description' => 'Added category pie charts, income-versus-spending comparisons, and top merchant graphs.'],
        ['date' => '2026-07-09', 'title' => 'Latest version highlights', 'description' => 'Added prominent latest additions cards to the version history page.'],
        ['date' => '2026-08-09', 'title' => 'Private Android app release', 'description' => 'Packaged Helios for Android, added Quantum Appstore update checks and improved the phone layout.'],
        ['date' => '2026-08-09', 'title' => 'Trusted Android fingerprint unlock', 'description' => 'Added a trusted mobile session so the Android app can reopen with fingerprint or device unlock instead of asking for email and password each time.'],
        ['date' => '2026-08-09', 'title' => 'Persistent mobile app sessions', 'description' => 'Changed Helios mobile sessions to stay signed in for 30 days and ask for fingerprint when the app is opened again.'],
        ['date' => '2026-08-09', 'title' => 'Mobile receipt camera scan', 'description' => 'Added Android receipt capture with on-device text recognition to prefill merchant, amount and purchased items.'],
        ['date' => '2026-08-10', 'title' => 'Password recovery', 'description' => 'Added secure email password reset links for users who forget their passwords.'],
    ];

    $numberedEntries = [];
    foreach ($entries as $index => $entry) {
        $sequence = $index + 1;
        $numberedEntries[] = $entry + [
            'sequence' => $sequence,
            'version' => version_number_for_addition($sequence),
        ];
    }

    return $numberedEntries;
}

function app_version(): string
{
    return version_number_for_addition(count(version_log()));
}
