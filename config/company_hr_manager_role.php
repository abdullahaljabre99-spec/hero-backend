<?php

return [
    'name' => 'مدير الموارد البشرية',
    'code' => 'system-hr-manager',
    'excluded_permission_prefixes' => [
        'platform.',
    ],
    'excluded_permission_keys' => [
        'employees.scope.direct_reports',
    ],
];
