<?php

/*
| Pages that exist in the code but are not in use. They answer 404 while their flag is off; set the env
| variable to true to bring one back.
*/
return [
    // Penyesuaian HPP, on unless switched off. Off only hides the pages: it changes no figure. To return to the HPP
    // without adjustments run `php artisan hpp:batalkan-penyesuaian`.
    'hpp_adjustment' => (bool) env('FEATURE_HPP_ADJUSTMENT', true),
    // TEMPORARY, for the trial period: every account with POS access may delete any sale of its branches, paid ones
    // included. Off by default; turn off again when the trial ends.
    'pos_trial_full_delete' => (bool) env('FEATURE_POS_TRIAL_FULL_DELETE', false),
    // Pengeluaran (/expenditure)
    'expenditure_pages' => (bool) env('FEATURE_EXPENDITURE_PAGES', false),
    // Pemasukan (/other-book list and data; "set-selesai" stays because the order list still calls it)
    'other_book_pages' => (bool) env('FEATURE_OTHER_BOOK_PAGES', false),
    // Stok Keluar (/stock-out). The stock ledger is not affected.
    'stock_out_pages' => (bool) env('FEATURE_STOCK_OUT_PAGES', false),
    // Jenis Stok Keluar (/stock-out-type)
    'stock_out_type_pages' => (bool) env('FEATURE_STOCK_OUT_TYPE_PAGES', false),
    // Loyalty Tier (/tier). /tier/list-tier stays on because the deposito and role pages read the tier names from it.
    'tier_pages' => (bool) env('FEATURE_TIER_PAGES', false),
    // Hak Akses / role editor (/roles, /role-menu). Access is managed per account in Akun Pengguna; roles stay as templates.
    'role_pages' => (bool) env('FEATURE_ROLE_PAGES', false),
];
