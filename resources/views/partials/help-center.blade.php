@php
    $topics = __('help-center.topics');
    $topicKeys = array_keys($topics);
    $initialTopic = in_array($helpTopic, $topicKeys, true) ? $helpTopic : ($topicKeys[0] ?? 'getting-started');
    $topicSearchIndex = [];
    foreach ($topics as $slug => $topic) {
        $chunks = [$topic['title'] ?? '', $topic['summary'] ?? ''];
        foreach ($topic['sections'] ?? [] as $section) {
            $chunks[] = $section['heading'] ?? '';
            foreach ($section['paragraphs'] ?? [] as $paragraph) {
                $chunks[] = $paragraph;
            }
            foreach ($section['steps'] ?? [] as $step) {
                $chunks[] = ($step['title'] ?? '').' '.($step['body'] ?? '');
            }
            foreach ($section['items'] ?? [] as $item) {
                $chunks[] = ($item['term'] ?? '').' '.($item['detail'] ?? '');
            }
            if (is_string($section['callout'] ?? null)) {
                $chunks[] = $section['callout'];
            }
        }
        $topicSearchIndex[$slug] = mb_strtolower(implode(' ', $chunks));
    }
@endphp

<div class="page-heading">
    <div>
        <h1>{{ __('help-center.title') }}</h1>
        <p class="workspace-project-name">{{ __('help-center.subtitle') }}</p>
    </div>
</div>

<section
    class="help-center"
    x-data="{
        active: @js($initialTopic),
        query: '',
        index: @js($topicSearchIndex),
        order: @js($topicKeys),
        matches(slug) {
            const q = this.query.trim().toLowerCase();
            if (!q) return true;
            return (this.index[slug] || '').includes(q);
        },
        visibleCount() {
            return this.order.filter((slug) => this.matches(slug)).length;
        },
        select(slug) {
            this.active = slug;
            try {
                const url = new URL(window.location.href);
                url.searchParams.set('panel', 'help');
                url.searchParams.set('topic', slug);
                window.history.replaceState(window.history.state, '', url.toString());
            } catch {}
        },
        onSearch() {
            if (!this.matches(this.active)) {
                const first = this.order.find((slug) => this.matches(slug));
                if (first) this.active = first;
            }
        }
    }">
    <div class="help-search-bar">
        <label class="sr-only" for="help-topic-search">{{ __('help-center.search_label') }}</label>
        <x-icon name="search" class="help-search-icon" />
        <input
            id="help-topic-search"
            type="search"
            x-model="query"
            x-on:input="onSearch()"
            placeholder="{{ __('help-center.search_placeholder') }}"
            autocomplete="off">
    </div>

    <div class="help-layout">
        <nav class="help-topic-nav" aria-label="{{ __('help-center.topics_label') }}">
            @foreach ($topics as $slug => $topic)
                <button
                    type="button"
                    class="help-topic-btn"
                    x-show="matches(@js($slug))"
                    :class="{ 'is-active': active === @js($slug) }"
                    :aria-current="active === @js($slug) ? 'page' : false"
                    x-on:click="select(@js($slug))">
                    <span>{{ $topic['title'] }}</span>
                </button>
            @endforeach
            <p class="field-hint help-no-matches" x-show="visibleCount() === 0" x-cloak>{{ __('help-center.no_matches') }}</p>
        </nav>

        <div class="help-mobile-picker">
            <label for="help-mobile-topic">{{ __('help-center.topics_label') }}</label>
            <select id="help-mobile-topic" x-model="active" x-on:change="select($event.target.value)">
                @foreach ($topics as $slug => $topic)
                    <option value="{{ $slug }}">{{ $topic['title'] }}</option>
                @endforeach
            </select>
        </div>

        <div class="help-article-column">
            @foreach ($topics as $slug => $topic)
                <article
                    class="help-article"
                    data-help-topic="{{ $slug }}"
                    x-show="active === @js($slug) && visibleCount() > 0"
                    @if ($slug !== $initialTopic) x-cloak @endif
                    aria-labelledby="help-topic-heading-{{ $slug }}">
                    <header class="help-article-header">
                        <h2 id="help-topic-heading-{{ $slug }}">{{ $topic['title'] }}</h2>
                        <p class="help-article-summary">{{ $topic['summary'] }}</p>
                    </header>

                    @foreach ($topic['sections'] ?? [] as $section)
                        <section class="help-section">
                            <h3>{{ $section['heading'] }}</h3>

                            @foreach ($section['paragraphs'] ?? [] as $paragraph)
                                <p>{{ $paragraph }}</p>
                            @endforeach

                            @if (! empty($section['steps']))
                                <ol class="help-steps">
                                    @foreach ($section['steps'] as $step)
                                        <li>
                                            <strong>{{ $step['title'] }}</strong>
                                            <p>{{ $step['body'] }}</p>
                                        </li>
                                    @endforeach
                                </ol>
                            @endif

                            @if (! empty($section['items']))
                                <dl class="help-definition-list">
                                    @foreach ($section['items'] as $item)
                                        <div>
                                            <dt>{{ $item['term'] }}</dt>
                                            <dd>{{ $item['detail'] }}</dd>
                                        </div>
                                    @endforeach
                                </dl>
                            @endif

                            @if (is_string($section['callout'] ?? null))
                                <p class="guide-callout">{{ $section['callout'] }}</p>
                            @endif
                        </section>
                    @endforeach

                    @if ($slug === 'github-integration')
                        <div class="action-row help-topic-actions">
                            <a class="button button-primary" href="{{ route('docs.github-app') }}">{{ __('help-center.open_github_guide') }}</a>
                            <button type="button" class="button button-secondary" wire:click="setPanel('settings')">{{ __('help-center.open_settings') }}</button>
                        </div>
                    @elseif ($slug === 'run-setup' || $slug === 'understanding-runs')
                        <div class="action-row help-topic-actions">
                            <button type="button" class="button button-secondary" wire:click="setPanel('rules')">{{ __('help-center.open_rules') }}</button>
                        </div>
                    @elseif ($slug === 'models-and-settings' || $slug === 'troubleshooting')
                        <div class="action-row help-topic-actions">
                            <button type="button" class="button button-secondary" wire:click="setPanel('settings')">{{ __('help-center.open_settings') }}</button>
                            <a class="button button-quiet" href="{{ route('docs.github-app') }}">{{ __('help-center.open_github_guide') }}</a>
                        </div>
                    @endif
                </article>
            @endforeach
        </div>
    </div>
</section>
