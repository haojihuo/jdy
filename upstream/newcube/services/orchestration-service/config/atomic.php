<?php

return [

    'metadata_url' => rtrim(env('ATOMIC_METADATA_URL', 'http://metadata-nginx'), '/'),

    'forms_url' => rtrim(env('ATOMIC_FORMS_URL', 'http://forms-nginx'), '/'),

    'workflow_url' => rtrim(env('ATOMIC_WORKFLOW_URL', 'http://workflow-nginx'), '/'),

    'rules_url' => rtrim(env('ATOMIC_RULES_URL', 'http://rules-nginx'), '/'),

    'data_factory_url' => rtrim(env('ATOMIC_DATAFACTORY_URL', 'http://datafactory-nginx'), '/'),

];
