<?php

// RES-B2-30: staff see only the two plain retry messages; the alerts reach the Owner's inbox alone and name no storage detail.
return [
    'retry' => 'The files could not be saved right now, so nothing was saved. Your entries are kept: choose the files again and press save in a few minutes.',
    'download_retry' => 'This file cannot be opened right now. It has not been removed; please try again in a few minutes.',
    'type' => 'File storage',
    'incident_title' => 'Reservation files are being kept on the server',
    'incident_summary' => 'Cloud storage for reservation files is unavailable or nearly full. New files are saved safely on the server and will be moved automatically later. Staff can keep working.',
    'warning_title' => 'Reservation file storage is filling up',
    'warning_summary' => 'Cloud storage for reservation files has passed 85% of its capacity. Plan more space or clean up before it fills.',
    'recovered_title' => 'Reservation file storage has recovered',
    'recovered_summary' => 'Cloud storage for reservation files is working again and every file kept on the server has been moved.',
];
