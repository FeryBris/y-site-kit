{{--
    A payment's PAY by square QR code at the end of an e-mail
    (PayBySquare::addToMail), embedded in the e-mail (mail apps block data:
    images); without the mail's message (a rendered preview) as a data URI.
    `caption`: a line under it, when the site gives one.
--}}
@props(['png', 'message' => null, 'caption' => null])
<table class="action" align="center" width="100%" cellpadding="0" cellspacing="0" role="presentation">
<tr>
<td align="center">
<img src="{{ $message ? $message->embedData($png, 'pay-by-square.png', 'image/png') : 'data:image/png;base64,'.base64_encode($png) }}" width="180" height="180" alt="PAY by square" style="display: block; width: 180px; height: 180px;">
@if (filled($caption))
<p style="margin-top: 8px;">{{ $caption }}</p>
@endif
</td>
</tr>
</table>
