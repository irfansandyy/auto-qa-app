@php
    $localMeta = $localTargetMeta ?? [];
    $portPresets = $localMeta['port_presets'] ?? [];
    $tunnelCommands = $localMeta['tunnel_commands'] ?? [];
    $isRemoteServer = (bool) ($localMeta['is_remote'] ?? false);
    $allowAnyLoopback = (bool) ($localMeta['allow_any_loopback'] ?? false);
    $configuredOrigins = $localMeta['configured_origins'] ?? [];
@endphp

<div class="localhost-panel" data-localhost-panel>
    <div class="localhost-panel-header">
        <span class="badge badge-neutral">{{ __('ui.localhost_mode.badge_local') }}</span>
        <span class="badge {{ $isRemoteServer ? 'badge-warning' : 'badge-success' }}">
            {{ $isRemoteServer ? __('ui.localhost_mode.badge_remote_env') : __('ui.localhost_mode.badge_local_env') }}
        </span>
    </div>

    <div class="field">
        <span class="field-label-text">{{ __('ui.localhost_mode.method_label') }}</span>
        <div class="localhost-method-toggle" role="group" aria-label="{{ __('ui.localhost_mode.method_label') }}">
            <button
                type="button"
                class="localhost-method-btn {{ $localAccessMethod === 'direct' ? 'is-active' : '' }}"
                wire:click="selectLocalAccessMethod('direct')"
                aria-pressed="{{ $localAccessMethod === 'direct' ? 'true' : 'false' }}"
                data-local-method="direct"
            >
                <span class="localhost-method-title">{{ __('ui.localhost_mode.method_direct') }}</span>
                <span class="localhost-method-desc">{{ __('ui.localhost_mode.method_direct_desc') }}</span>
            </button>
            <button
                type="button"
                class="localhost-method-btn {{ $localAccessMethod === 'tunnel' ? 'is-active' : '' }}"
                wire:click="selectLocalAccessMethod('tunnel')"
                aria-pressed="{{ $localAccessMethod === 'tunnel' ? 'true' : 'false' }}"
                data-local-method="tunnel"
            >
                <span class="localhost-method-title">{{ __('ui.localhost_mode.method_tunnel') }}</span>
                <span class="localhost-method-desc">{{ __('ui.localhost_mode.method_tunnel_desc') }}</span>
            </button>
        </div>
    </div>

    @if ($localAccessMethod === 'direct')
        @if ($isRemoteServer)
            <div class="notice notice-warning localhost-callout">
                {{ __('ui.localhost_mode.remote_warning') }}
            </div>
        @endif

        <div class="field">
            <span class="field-label-text">{{ __('ui.localhost_mode.quick_ports') }}</span>
            <div class="localhost-port-presets">
                @foreach ($portPresets as $preset)
                    <button
                        type="button"
                        class="localhost-preset-chip {{ $localPort === $preset['port'] ? 'is-active' : '' }}"
                        wire:click="applyLocalPortPreset('{{ $preset['port'] }}')"
                        title="{{ $preset['stack'] }}"
                    >
                        :{{ $preset['label'] }}
                        <span>{{ $preset['stack'] }}</span>
                    </button>
                @endforeach
            </div>
        </div>

        <div class="localhost-builder-grid">
            <div class="field">
                <label for="localScheme">{{ __('ui.localhost_mode.scheme') }}</label>
                <select id="localScheme" wire:model.live="localScheme">
                    <option value="http">http://</option>
                    <option value="https">https://</option>
                </select>
            </div>
            <div class="field">
                <label for="localHost">{{ __('ui.localhost_mode.host') }}</label>
                <select id="localHost" wire:model.live="localHost">
                    <option value="localhost">localhost</option>
                    <option value="127.0.0.1">127.0.0.1</option>
                </select>
            </div>
            <div class="field">
                <label for="localPort">{{ __('ui.localhost_mode.port') }}</label>
                <input id="localPort" wire:model.live.debounce.250ms="localPort" type="text" inputmode="numeric" maxlength="5" placeholder="3000">
            </div>
            <div class="field">
                <label for="localPath">{{ __('ui.localhost_mode.path') }} <span class="optional">{{ __('ui.optional') }}</span></label>
                <input id="localPath" wire:model.live.debounce.250ms="localPath" type="text" maxlength="200" placeholder="{{ __('ui.localhost_mode.path_placeholder') }}">
            </div>
        </div>

        <div class="field">
            <label for="websiteUrl">{{ __('ui.localhost_mode.resolved_url') }}</label>
            <input
                id="websiteUrl"
                wire:model.live.debounce.300ms="websiteUrl"
                type="url"
                placeholder="http://localhost:3000"
                required
                aria-describedby="localhost-url-hint @error('websiteUrl') website-error @enderror"
                @error('websiteUrl') aria-invalid="true" @enderror
            >
            <span class="field-hint" id="localhost-url-hint">{{ __('ui.localhost_mode.resolved_url_hint') }}</span>
            @error('websiteUrl')
                <span id="website-error" class="field-error">{{ $message }}</span>
            @enderror
        </div>

        <p class="guide-callout localhost-policy-note">
            @if ($allowAnyLoopback)
                {{ __('ui.localhost_mode.local_ready_loopback') }}
            @elseif ($configuredOrigins !== [])
                {{ __('ui.localhost_mode.local_allowlist_only', ['origins' => implode(', ', $configuredOrigins)]) }}
            @else
                {{ __('ui.localhost_mode.local_allowlist_empty') }}
            @endif
        </p>

        <div class="localhost-probe-row">
            <button
                type="button"
                class="button button-secondary button-compact"
                wire:click="probeLocalTarget"
                wire:loading.attr="disabled"
                wire:target="probeLocalTarget"
            >
                <x-icon name="refresh" />
                <span wire:loading.remove wire:target="probeLocalTarget">{{ __('ui.localhost_mode.probe_direct_button') }}</span>
                <span wire:loading wire:target="probeLocalTarget">{{ __('ui.localhost_mode.probing') }}</span>
            </button>
        </div>
    @else
        <div class="localhost-tunnel-steps">
            <div class="field">
                <span class="field-label-text">{{ __('ui.localhost_mode.tunnel_step_1') }}</span>
                <div class="localhost-tunnel-port-row">
                    <div class="localhost-port-presets">
                        @foreach ($portPresets as $preset)
                            <button
                                type="button"
                                class="localhost-preset-chip {{ $localPort === $preset['port'] ? 'is-active' : '' }}"
                                wire:click="applyLocalPortPreset('{{ $preset['port'] }}')"
                                title="{{ $preset['stack'] }}"
                            >
                                :{{ $preset['label'] }}
                            </button>
                        @endforeach
                    </div>
                    <input
                        id="tunnelLocalPort"
                        class="localhost-port-inline"
                        wire:model.live.debounce.200ms="localPort"
                        type="text"
                        inputmode="numeric"
                        maxlength="5"
                        aria-label="{{ __('ui.localhost_mode.port') }}"
                        placeholder="3000"
                    >
                </div>
            </div>

            <div class="field">
                <span class="field-label-text">{{ __('ui.localhost_mode.tunnel_step_2') }}</span>
                <div class="localhost-command-list">
                    @foreach ($tunnelCommands as $item)
                        <div class="localhost-command-item" x-data="{ copied: false }">
                            <div class="localhost-command-meta">
                                <strong>{{ $item['name'] }}</strong>
                                <span>{{ $item['note'] }}</span>
                            </div>
                            <div class="localhost-command-box">
                                <code>{{ $item['command'] }}</code>
                                <button
                                    type="button"
                                    class="button button-quiet button-compact"
                                    x-on:click="navigator.clipboard?.writeText(@js($item['command'])).then(() => { copied = true; setTimeout(() => copied = false, 1800); })"
                                >
                                    <span x-show="!copied">{{ __('ui.localhost_mode.copy_command') }}</span>
                                    <span x-show="copied" x-cloak>{{ __('ui.localhost_mode.copied') }}</span>
                                </button>
                            </div>
                        </div>
                    @endforeach
                </div>
            </div>

            <div class="field">
                <label for="localTunnelUrl">{{ __('ui.localhost_mode.tunnel_step_3') }}</label>
                <input
                    id="localTunnelUrl"
                    wire:model.live.debounce.300ms="localTunnelUrl"
                    type="url"
                    placeholder="{{ __('ui.localhost_mode.tunnel_url_placeholder') }}"
                    required
                    aria-describedby="tunnel-url-hint @error('localTunnelUrl') tunnel-url-error @enderror"
                    @error('localTunnelUrl') aria-invalid="true" @enderror
                >
                <span class="field-hint" id="tunnel-url-hint">{{ __('ui.localhost_mode.tunnel_url_hint') }}</span>
                @error('localTunnelUrl')
                    <span id="tunnel-url-error" class="field-error">{{ $message }}</span>
                @enderror
            </div>

            <div class="localhost-probe-row">
                <button
                    type="button"
                    class="button button-secondary button-compact"
                    wire:click="probeLocalTarget"
                    wire:loading.attr="disabled"
                    wire:target="probeLocalTarget"
                >
                    <x-icon name="refresh" />
                    <span wire:loading.remove wire:target="probeLocalTarget">{{ __('ui.localhost_mode.probe_tunnel_button') }}</span>
                    <span wire:loading wire:target="probeLocalTarget">{{ __('ui.localhost_mode.probing') }}</span>
                </button>
            </div>
        </div>
    @endif

    @if (is_array($localProbe))
        <div class="notice {{ $localProbe['tone'] === 'success' ? 'notice-success' : ($localProbe['tone'] === 'warning' ? 'notice-warning' : 'notice-error') }} localhost-probe-result" role="status">
            <strong>{{ $localProbe['message'] }}</strong>
            @if (! empty($localProbe['hint']))
                <p>{{ $localProbe['hint'] }}</p>
            @endif
        </div>
    @endif
</div>
