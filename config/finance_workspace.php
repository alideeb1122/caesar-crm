<?php

return [
    // FIN-V5-29: the Finance spreadsheet workspace. Off until its review; while off every workspace route answers 404, the menu
    // hides it and the daily report shows no workbook picker. Turning it on is a configuration change, not a code change.
    'enabled' => (bool) env('FINANCE_WORKSPACE_ENABLED', false),

    // Largest saved workbook (the editor's JSON snapshot) in bytes. FinanceWorkbookSnapshot::limit() lowers it further to what
    // post_max_size and memory_limit of the server allow; 24 MB needs post_max_size >= 25M and memory_limit >= 512M.
    'max_snapshot_bytes' => (int) env('FINANCE_WORKSPACE_MAX_BYTES', 24 * 1024 * 1024),

    // Workbooks one account may keep, and workbooks one daily report may carry.
    'max_workbooks' => 300,
    'max_report_workbooks' => 10,
];
