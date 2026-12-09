<?php

return [
    /*
     * Add only reviewed, institution-confirmed counting policy definitions.
     * Activation is a separate deployment setting (ARTA_COUNTING_POLICY_VERSION).
     * Local testing conventions are not stored here and cannot be activated
     * through this registry.
     */
    'counting_policies' => [
        // No officially confirmed receipt-day, break, or after-hours convention
        // is registered yet. Do not add one without its authoritative review.
    ],
];
