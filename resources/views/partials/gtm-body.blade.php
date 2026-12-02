@php
    $gtmConfig = app(\App\Services\Google\GoogleEnvironmentGuard::class)->resolveGtmConfig();
    $gtmContainerId = ($gtmConfig['enabled'] ?? false) && is_string($gtmConfig['container_id'] ?? null)
        ? $gtmConfig['container_id']
        : null;
@endphp
@if ($gtmContainerId !== null)
<!-- Google Tag Manager (noscript) -->
<noscript><iframe src="https://www.googletagmanager.com/ns.html?id={{ urlencode($gtmContainerId) }}"
height="0" width="0" style="display:none;visibility:hidden"></iframe></noscript>
<!-- End Google Tag Manager (noscript) -->
@endif

