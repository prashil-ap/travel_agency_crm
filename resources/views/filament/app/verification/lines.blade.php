@php $lines = \App\Filament\App\Resources\Verification\VerificationResource::displayLines($getRecord()); @endphp
<table class="ds-report w-full text-sm">
    <thead>
        <tr class="border-b border-gray-200 text-left">
            <th class="py-2 pe-3">{{ __('Account') }}</th><th class="py-2 pe-3">{{ __('Description') }}</th><th class="py-2 pe-3">{{ __('Party') }}</th>
            <th class="py-2 pe-3 text-end">{{ __('Debit') }}</th><th class="py-2 text-end">{{ __('Credit') }}</th>
        </tr>
    </thead>
    <tbody>
        @foreach ($lines as $l)
            <tr class="border-b border-gray-100">
                <td class="py-1.5 pe-3">{{ $l['account'] }}</td>
                <td class="py-1.5 pe-3">{{ $l['description'] }}</td>
                <td class="py-1.5 pe-3 text-gray-500">{{ $l['party'] }}</td>
                <td class="py-1.5 pe-3 text-end">{{ $l['debit'] }}</td>
                <td class="py-1.5 text-end">{{ $l['credit'] }}</td>
            </tr>
        @endforeach
    </tbody>
</table>
