<?php

return [
    // 'local' is private by default; set to 's3' after configuring the S3 disk.
    'private_disk' => env('WASLA_PRIVATE_DISK', 'local'),
    'seeker_upload_bytes' => (int) env('WASLA_SEEKER_UPLOAD_BYTES', 104857600),
    'company_upload_bytes' => (int) env('WASLA_COMPANY_UPLOAD_BYTES', 52428800),
    'company_upload_count' => (int) env('WASLA_COMPANY_UPLOAD_COUNT', 25),
    'company_document_retention_days' => (int) env('WASLA_COMPANY_DOCUMENT_RETENTION_DAYS', 90),
    'purge_retired_uploads' => (bool) env('WASLA_PURGE_RETIRED_UPLOADS', false),
    'schedule_upload_cleanup' => (bool) env('WASLA_SCHEDULE_UPLOAD_CLEANUP', true),
    'session_max_minutes' => (int) env('WASLA_SESSION_MAX_MINUTES', 720),
    'allow_native_tokens' => (bool) env('WASLA_ALLOW_NATIVE_TOKENS', false),
    'otp_minutes' => 15,
    'password_reset_otp_minutes' => 15,
    'password_reset_session_minutes' => 10,
    'max_cv_kb' => 5120,
    'skill_dictionary' => [
        'PHP' => ['php'], 'Laravel' => ['laravel'], 'MySQL' => ['mysql'],
        'JavaScript' => ['javascript', 'js'], 'React' => ['react', 'react.js'],
        'Vue' => ['vue', 'vue.js'], 'Node.js' => ['node.js', 'nodejs'],
        'Python' => ['python'], 'Django' => ['django'], 'Git' => ['git'],
        'Docker' => ['docker'], 'Linux' => ['linux'], 'REST API' => ['rest api', 'restful'],
        'Excel' => ['excel', 'إكسل'], 'Accounting' => ['accounting', 'محاسبة'],
        'Sales' => ['sales', 'مبيعات'], 'Marketing' => ['marketing', 'تسويق'],
        'Customer Service' => ['customer service', 'خدمة العملاء'],
        'Project Management' => ['project management', 'إدارة المشاريع'],
        'Time Management' => ['time management', 'إدارة الوقت'],
        'English' => ['english', 'الإنجليزية', 'اللغة الإنجليزية'],
        'Arabic' => ['arabic', 'العربية', 'اللغة العربية'],
    ],
];
