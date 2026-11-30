<?php

/*
| Entitlement codes that must be explicitly decided (included as a manual line, or marked not
| applicable with a reason) before a final settlement can be submitted for review or approved, when
| the company has not set its own list (termination_settings.required_entitlements). These are NAMES
| only: HERO computes no end-of-service, notice or statutory amount; a person records any such amount
| as an attributed manual line. Set a company list to [] to declare that none apply.
*/
return [
    'default_required_entitlements' => ['end_of_service_benefit', 'notice_pay'],
];
