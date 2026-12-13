<?php

return [
    'title' => 'Help & Documentation',
    'subtitle' => 'Guides for configuring projects, running automated and guided QA, verifying repairs, and publishing pull requests.',
    'topics_label' => 'Help topics',
    'search_label' => 'Filter help topics',
    'search_placeholder' => 'Search topics (e.g. test account, sandbox, pull request, GitHub)…',
    'no_matches' => 'No help topics match that search.',
    'open_github_guide' => 'Open visual GitHub App guide',
    'open_settings' => 'Open Settings',
    'open_rules' => 'Open QA Rules',
    'topics' => [
        'getting-started' => [
            'title' => 'Getting started',
            'summary' => 'How TRACE observes your app, links source commits, verifies repairs in a sandbox, and gates pull requests.',
            'sections' => [
                [
                    'heading' => 'How TRACE works end-to-end',
                    'steps' => [
                        ['title' => '1. Register a project', 'body' => 'Add your target website URL (public or local staging) and optionally connect its GitHub repository and base branch.'],
                        ['title' => '2. Configure QA focus & run setup', 'body' => 'Choose Checks only or Test and repair, select Standard or Extended depth, pick QA rule sectors, and optionally provide Run guidance or a saved website test account.'],
                        ['title' => '3. Observe in an isolated browser', 'body' => 'TRACE runs an isolated Playwright browser worker across desktop and mobile viewports, capturing console/network errors, layout/accessibility issues, screenshots, and rule evidence.'],
                        ['title' => '4. Diagnose, repair & verify in sandbox', 'body' => 'When Test and repair is enabled with a connected repository and model, TRACE inspects the exact source revision, stages code edits, and runs build/test/lint/HTTP checks inside an isolated sandbox.'],
                        ['title' => '5. Review changes & publish PR', 'body' => 'Inspect every file diff and verification check in the Changes tab before opening a draft PR, opening a ready PR, or merging into your repository.'],
                    ],
                ],
                [
                    'heading' => 'Workspace navigation',
                    'items' => [
                        ['term' => 'Runs', 'detail' => 'Launch QA runs, monitor live progress, and inspect full run reports, findings, screenshots, verification checks, and timelines.'],
                        ['term' => 'Changes', 'detail' => 'Review proposed file diffs, switch between repair candidates, select which files to include, and publish or merge pull requests.'],
                        ['term' => 'Rules', 'detail' => 'Browse the QA rule catalog and choose which sectors and rules TRACE prioritizes during runs.'],
                        ['term' => 'Files & Git', 'detail' => 'Inspect repository source files, commit history, and branches directly inside TRACE.'],
                        ['term' => 'Pull requests', 'detail' => 'Review open, draft, and merged pull requests created by TRACE, mark drafts ready, or merge directly once checks pass.'],
                        ['term' => 'Settings', 'detail' => 'Configure AI model providers, GitHub account & app permissions, language, light/dark theme, accent color, and profile photo.'],
                    ],
                ],
            ],
        ],
        'run-setup' => [
            'title' => 'Run setup & modes',
            'summary' => 'Configure Checks only vs Test and repair, review depth, Run guidance, QA focus areas, and saved setup preferences.',
            'sections' => [
                [
                    'heading' => 'Run modes',
                    'items' => [
                        ['term' => 'Checks only', 'detail' => 'Reviews the website and connected source repository without proposing code edits or opening pull requests. Ideal for auditing production or staging safely.'],
                        ['term' => 'Test and repair', 'detail' => 'Runs the same QA checks, then diagnoses observed defects against your authorized repository revision, stages a code repair, and verifies it inside an isolated sandbox before offering PR publication.'],
                    ],
                ],
                [
                    'heading' => 'Review depth',
                    'items' => [
                        ['term' => 'Standard', 'detail' => 'Faster pass covering key pages, core browser checks, and primary source/dependency signals (typically 1–2 minutes).'],
                        ['term' => 'Extended', 'detail' => 'Broader multi-page crawl and deeper sector inspection across desktop and mobile viewports with thorough verification (typically 2–6 minutes).'],
                    ],
                ],
                [
                    'heading' => 'Run guidance & prompt generation',
                    'paragraphs' => [
                        'Leave Run guidance blank to let TRACE automatically select pages and checks based on your QA focus areas. Add specific instructions when you want to prioritize a flow (for example, testing search, sorting, checkout, or a specific mobile layout).',
                        'Click Generate prompt when the field is empty to draft structured QA guidance tailored to your project. Any secret values matching your saved or temporary test account are automatically redacted before saving.',
                    ],
                ],
                [
                    'heading' => 'Saved preferences & Reset setup',
                    'paragraphs' => [
                        'Run mode, publication mode, review depth, Run guidance, QA focus areas, and the Allow test writes toggle are saved automatically per project and persist across runs and reloads.',
                        'Use Reset setup inside Run setup at any time to restore the project to its default mode, depth, empty guidance, and full QA focus set.',
                    ],
                ],
            ],
        ],
        'test-accounts' => [
            'title' => 'Website test accounts & test data',
            'summary' => 'Sign into authenticated pages safely using saved or temporary credentials, custom fields, and opt-in write permissions.',
            'sections' => [
                [
                    'heading' => 'Saved vs temporary accounts',
                    'items' => [
                        ['term' => 'Use saved account', 'detail' => 'Stores encrypted test credentials on the project so you do not have to re-enter them before every run. Passwords and secret custom fields are never displayed back in plain text.'],
                        ['term' => 'Use temporary account', 'detail' => 'Uses credentials for a single run only and clears password/secret fields from the form immediately after queueing.'],
                        ['term' => 'Email or username', 'detail' => 'TRACE can sign in with an email address, a username, or both. Leave a field blank when the sign-in form does not use it.'],
                        ['term' => 'Custom sign-in fields', 'detail' => 'Add extra fields (such as Workspace ID, Tenant, or OTP/PIN) marked as Text or Secret. Labels containing password, token, secret, or API key are automatically forced to Secret.'],
                    ],
                ],
                [
                    'heading' => 'Allow the requested changes to test data',
                    'paragraphs' => [
                        'By default, TRACE avoids destructive or state-changing form submissions during browser QA. Enable "Allow the requested changes to test data" when you want guided scenarios to test creating, updating, or toggling records inside a dedicated test account.',
                        'This setting requires a test account, is saved per project across runs, and is automatically cleared if you remove the saved test account or click Reset setup.',
                    ],
                    'callout' => 'Never use personal or production administrator credentials. Always use a disposable staging or QA test account.',
                ],
                [
                    'heading' => 'Credential isolation & redaction',
                    'paragraphs' => [
                        'When a test account is used, TRACE strips credentials from Run guidance, masks form values in authenticated screenshots, and excludes request bodies and secret tokens from downloadable diagnostic traces.',
                    ],
                ],
            ],
        ],
        'understanding-runs' => [
            'title' => 'Understanding run results',
            'summary' => 'How to read run statuses, collapsible sections, Model diagnosis, Verification results, findings, and timelines.',
            'sections' => [
                [
                    'heading' => 'Navigating long runs',
                    'paragraphs' => [
                        'Every section in a run can be expanded or minimized individually by clicking its header row. Use the Collapse all sections / Expand all sections button in the run metadata bar to fold or unfold the entire page at once.',
                        'Collapsed state is remembered per run while you filter findings or switch tabs. Browser Find-in-page (Ctrl+F / Cmd+F) and #finding links automatically expand any collapsed section containing the match.',
                    ],
                ],
                [
                    'heading' => 'Key sections explained',
                    'items' => [
                        ['term' => 'Rule results & Reference rules', 'detail' => 'Collapsed by default at the top. Shows pass/fail/skip counts for every executable QA rule and lists the guidance rules consulted during the run.'],
                        ['term' => 'Report summary', 'detail' => 'Concise Markdown summary of the pages sampled, sectors reviewed, and defects observed.'],
                        ['term' => 'Repair summary & Model diagnosis', 'detail' => 'Explains the root causes and exact code/dependency fixes prepared by the model, with links to addressed findings and the Changes view.'],
                        ['term' => 'Verification results', 'detail' => 'Displays the final verification checks run against the exact proposed patch (such as test suites, linters, builds, and HTTP checks). Earlier pre-fix baseline failures are tucked into a collapsed disclosure so final results stay unambiguous.'],
                        ['term' => 'Model activity', 'detail' => 'Shows the chronological reasoning steps and tool calls executed during the run, with an Expand/Collapse all control for reasoning blocks.'],
                        ['term' => 'Sector coverage & Findings', 'detail' => 'Breaks down coverage by QA sector (UI, Security, Backend, Database, Performance, etc.) with filters by sector and severity, plus CISA KEV flags for exploited dependency CVEs.'],
                        ['term' => 'Browser activity & Run timeline', 'detail' => 'Displays the latest browser screenshot and a step-by-step timeline with expandable per-step screenshots.'],
                    ],
                ],
            ],
        ],
        'changes-and-prs' => [
            'title' => 'Changes & pull requests',
            'summary' => 'Review diffs, select files, understand deployment commit binding, and publish or merge pull requests.',
            'sections' => [
                [
                    'heading' => 'Reviewing & selecting changes',
                    'paragraphs' => [
                        'Open the Changes tab (or click Review changes from a run) to inspect syntax-highlighted diffs file by file. When multiple repair candidates exist, use the Candidate version picker to compare them.',
                        'You can check or uncheck individual files before publishing so only the exact files you approve are committed to the repair branch.',
                    ],
                ],
                [
                    'heading' => 'Publication modes',
                    'items' => [
                        ['term' => 'Draft pull request', 'detail' => 'Creates a draft PR on GitHub so your team can review CI checks and code before marking it ready for review.'],
                        ['term' => 'Open pull request', 'detail' => 'Creates a standard open PR ready for immediate review and merge.'],
                        ['term' => 'Auto-merge / Pull to repo', 'detail' => 'Requests GitHub auto-merge (or merges once repository rules pass). Repository branch protection rules always remain in control.'],
                        ['term' => 'Suggest only (project policy)', 'detail' => 'Stages verified diffs in TRACE without pushing branches or opening PRs automatically.'],
                    ],
                ],
                [
                    'heading' => 'Deployment commit binding (SHA)',
                    'paragraphs' => [
                        'For verified pull request publication, TRACE checks that the repository commit matches the deployed application revision. Set a deployed commit SHA on the project or expose the X-AutoQA-Commit HTTP response header from your staging server.',
                        'If no deployed SHA is recorded, TRACE falls back to the latest commit on the configured base branch for review, and marks the source revision as unverified.',
                    ],
                ],
            ],
        ],
        'github-integration' => [
            'title' => 'GitHub App & permissions',
            'summary' => 'Connect your GitHub account, install the TRACE GitHub App, and grant read or write permissions for repositories.',
            'sections' => [
                [
                    'heading' => 'Setup steps',
                    'steps' => [
                        ['title' => '1. Install the TRACE GitHub App', 'body' => 'Open Settings → GitHub connection and install the app on the personal account or organization that owns your target repositories.'],
                        ['title' => '2. Connect your GitHub account', 'body' => 'Sign in with GitHub in Settings so TRACE can verify your repository permissions and act only on repositories you are authorized to access.'],
                        ['title' => '3. Link the repository to your project', 'body' => 'Paste the repository URL (https://github.com/owner/repo) and base branch in Project settings, then click Check connection to confirm access.'],
                    ],
                ],
                [
                    'heading' => 'Required permissions',
                    'items' => [
                        ['term' => 'Read-only QA & source audit', 'detail' => 'Requires Contents (Read-only) and Metadata (Read-only). Allows source review, dependency auditing, and diff proposals without pushing branches.'],
                        ['term' => 'Publishing & merging PRs', 'detail' => 'Requires Contents (Read & write) and Pull requests (Read & write), plus write permission on your connected GitHub account.'],
                    ],
                    'callout' => 'Need step-by-step screenshots? Open the full illustrated GitHub App setup guide from the button below.',
                ],
            ],
        ],
        'models-and-settings' => [
            'title' => 'Models, themes & settings',
            'summary' => 'Configure AI model providers, fallback keys, workspace language, light/dark themes, and accent colors.',
            'sections' => [
                [
                    'heading' => 'AI model configuration',
                    'paragraphs' => [
                        'Configure your preferred model provider in Settings → Model settings. A connected model is required for guided browser review, AI prompt generation, and automated Test and repair.',
                        'If a model is temporarily unavailable or unconfigured, you can still run Checks only audits for rule-based browser and dependency checks.',
                    ],
                ],
                [
                    'heading' => 'Appearance & language',
                    'items' => [
                        ['term' => 'Language', 'detail' => 'Switch between English and Bahasa Indonesia in Settings. All workspace navigation, run sections, verification labels, and help guides follow your preference.'],
                        ['term' => 'Theme', 'detail' => 'Choose Light or Dark mode to match your ambient working environment.'],
                        ['term' => 'Accent color', 'detail' => 'Pick among Pine Teal (default), Slate Blue, Terracotta, Indigo, and Graphite. Semantic pass/warn/error colors stay fixed so severity and verification status are always unmistakable.'],
                    ],
                ],
            ],
        ],
        'troubleshooting' => [
            'title' => 'Troubleshooting',
            'summary' => 'Quick fixes for connection errors, unverified commits, sandbox failures, and PR status sync.',
            'sections' => [
                [
                    'heading' => 'Common issues & solutions',
                    'items' => [
                        ['term' => 'Connection check fails or Access denied', 'detail' => 'Verify the TRACE GitHub App is installed on the target repository in GitHub settings, then reconnect your GitHub account in Settings → GitHub connection.'],
                        ['term' => 'Publishing blocked: unverified revision', 'detail' => 'Configure the deployed commit SHA in Project settings or emit the X-AutoQA-Commit header from your staging environment so TRACE can verify the patch matches the live build.'],
                        ['term' => 'Model unavailable / rate-limited', 'detail' => 'Check your API key or model endpoint in Settings → Model settings, or click Switch to Checks only on the Runs banner to run non-repair checks immediately.'],
                        ['term' => 'Draft PR banner still visible after merging on GitHub', 'detail' => 'TRACE automatically syncs merged/closed PR status when you open the Pull requests tab or refresh the run (cached up to 60 seconds). Refresh the page once the merge completes on GitHub.'],
                        ['term' => 'Sandbox verification did not pass', 'detail' => 'Expand Verification results on the run to inspect the failing final command output, and review the diff in Changes before deciding whether to adjust or re-run.'],
                    ],
                ],
            ],
        ],
    ],
];
