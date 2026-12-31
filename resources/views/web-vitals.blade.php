{{-- The web-vitals module's script: @include('y-site-kit::web-vitals', ['page' => $pageKey]) - nothing with the module off. --}}
{!! \YSiteKit\WebVitals\WebVitals::script($page ?? null, $nonce ?? null) !!}
