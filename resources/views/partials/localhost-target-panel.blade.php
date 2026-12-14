@php
    $portPresets = $localTargetMeta['port_presets'] ?? [];
    $tunnelCommands = $localTargetMeta['tunnel_commands'] ?? [];
    $legacyDirect = (bool) ($localTargetMeta['legacy_direct'] ?? false);
@endphp

<div class="localhost-panel" data-localhost-panel>
    <div class="localhost-panel-header">
        <span class="badge badge-neutral">{{ __('ui.localhost_mode.badge_local') }}</span>
        <span class="badge badge-success">{{ __('ui.localhost_mode.badge_cloudflare') }}</span>
    </div>

    @if ($legacyDirect)
        <div class="notice notice-warning localhost-callout" role="status">
            {{ __('ui.localhost_mode.legacy_direct_warning') }}
        </div>
    @endif

    <p class="guide-callout">{{ __('ui.localhost_mode.tunnel_intro') }}</p>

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

        <p class="guide-callout localhost-policy-note">{{ __('ui.localhost_mode.tunnel_ephemeral_warning') }}</p>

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

    @if (is_array($localProbe))
        <div class="notice {{ $localProbe['tone'] === 'success' ? 'notice-success' : ($localProbe['tone'] === 'warning' ? 'notice-warning' : 'notice-error') }} localhost-probe-result" role="status">
            <strong>{{ $localProbe['message'] }}</strong>
            @if (! empty($localProbe['hint']))
                <p>{{ $localProbe['hint'] }}</p>
            @endif
        </div>
    @endif
</div>
