@php
    $phone = trim((string) $settings['store_phone']);
    $wa = wa_number($settings['site_whatsapp']);
@endphp
<div class="enquire">
    @if ($wa !== '')
        <a class="btn-wa" target="_blank" rel="noopener"
           href="https://wa.me/{{ $wa }}?text={{ rawurlencode('Hi, I would like to know about: '.$about) }}">
            <i class="fa-brands fa-whatsapp"></i> Ask about this on WhatsApp
        </a>
    @endif
    @if ($phone !== '')
        <a class="btn-call" href="tel:{{ preg_replace('/[^0-9+]/', '', $phone) }}"><i class="fa-solid fa-phone"></i> Call {{ $phone }}</a>
    @endif
</div>
<div class="note">
    <i class="fa-solid fa-store"></i>
    <div>Online ordering is not available yet. Visit the store or contact us to {{ $verb }}.</div>
</div>
