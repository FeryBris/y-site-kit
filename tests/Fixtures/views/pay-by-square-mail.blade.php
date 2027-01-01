<x-mail::message>
Zaplaťte, prosím.
@isset($payBySquare)
<x-mail::pay-by-square :png="$payBySquare" :message="$message ?? null" :caption="$caption ?? null" />
@endisset
</x-mail::message>
