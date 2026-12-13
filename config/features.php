<?php

$phaseTwo = filter_var(env('WASLA_PHASE_2_ENABLED', true), FILTER_VALIDATE_BOOLEAN);
$enabled = fn (string $name): bool => filter_var(env($name, $phaseTwo), FILTER_VALIDATE_BOOLEAN);

return [
    'extended_profile' => $enabled('WASLA_FEATURE_EXTENDED_PROFILE'),
    'cv_parsing' => $enabled('WASLA_FEATURE_CV_PARSING'),
    'ats_analysis' => $enabled('WASLA_FEATURE_ATS_ANALYSIS'),
    'pdf_cv' => $enabled('WASLA_FEATURE_PDF_CV'),
    'recommendations' => $enabled('WASLA_FEATURE_RECOMMENDATIONS'),
    'candidate_discovery' => $enabled('WASLA_FEATURE_CANDIDATE_DISCOVERY'),
    'saved_jobs' => $enabled('WASLA_FEATURE_SAVED_JOBS'),
    'seeker_dashboard' => $enabled('WASLA_FEATURE_SEEKER_DASHBOARD'),
    'discovery' => $enabled('WASLA_FEATURE_DISCOVERY'),
    'subscriptions' => $enabled('WASLA_FEATURE_SUBSCRIPTIONS'),
    'admin_employees' => $enabled('WASLA_FEATURE_ADMIN_EMPLOYEES'),
    'admin_dashboard' => $enabled('WASLA_FEATURE_ADMIN_DASHBOARD'),
    'exports' => $enabled('WASLA_FEATURE_EXPORTS'),
    'job_alerts' => $enabled('WASLA_FEATURE_JOB_ALERTS'),
];
