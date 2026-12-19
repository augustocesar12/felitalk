<?php

return [
    'disk' => env('DIGITAL_SALES_DISK', 'r2'),
    'max_pdf_kilobytes' => (int) env('DIGITAL_SALES_MAX_PDF_KB', 51200),
    'download_link_minutes' => (int) env('DIGITAL_SALES_LINK_MINUTES', 30),
];
