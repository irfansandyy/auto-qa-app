<?php

return [
    'repair' => 'Repair summary',
    'changed_files' => '{1} 1 file changed|[2,*] :count files changed',
    'patch_state' => [
        'proposed' => 'Proposed',
        'verified' => 'Verified',
        'published' => 'Pull request created',
    ],
    'review_changes' => 'Review changes',
    'view_run' => 'Open run summary',
    'create_draft' => 'Create draft pull request',
    'create_auto_merge' => 'Create PR and enable auto-merge',
    'confirm_draft' => 'Create a draft pull request for this verified patch?',
    'confirm_auto_merge' => 'Create a pull request and ask GitHub to merge it when the repository’s requirements pass?',
    'publication' => [
        'opened' => 'Pull request opened',
        'auto_merge_enabled' => 'GitHub auto-merge requested',
        'auto_merge_hint' => 'GitHub handles the merge once the repository’s requirements are met.',
    ],
    'review_pr' => 'Review pull request',
    'verification' => [
        'passed' => 'All verification checks passed.',
        'incomplete' => 'Verification did not establish that the repair was ready to publish.',
    ],
    'gates' => [
        'baseline_suite' => 'Existing tests on original code',
        'baseline_regression_assertion' => 'Issue reproduced on original code',
        'patched_regression' => 'Regression test with the patch',
        'patched_suite' => 'Existing tests with the patch',
        'original_replay' => 'Original browser journey with the patch',
        'control_replay' => 'Independent browser journey with the patch',
    ],
    'gate_status' => [
        'passed' => 'Passed',
        'failed' => 'Did not pass',
        'not_recorded' => 'No result',
    ],
    'tests' => '{0} 0 tests|{1} 1 test|[2,*] :count tests',
    'revisited_pages' => '{1} Revisited 1 page with a previously recorded issue.|[2,*] Revisited :count pages with previously recorded issues.',
    'kev' => [
        'title' => 'CISA catalog',
        'status' => [
            'reviewed' => 'Checked',
            'unavailable' => 'Unavailable',
            'not_needed' => 'No CVE IDs to check',
            'not_checked' => 'No result',
            'disabled' => 'Disabled',
        ],
        'matches' => '{1} 1 CVE appears in the known exploited vulnerabilities catalog.|[2,*] :count CVEs appear in the known exploited vulnerabilities catalog.',
    ],
    'finding' => [
        'installed' => 'Installed version',
        'fixed_versions' => 'Fixed versions',
        'cves' => 'CVE IDs',
        'kev_cves' => 'Listed by CISA',
        'viewport' => 'Viewport',
        'viewport_label' => ['desktop' => 'Desktop', 'mobile' => 'Mobile'],
    ],
];
