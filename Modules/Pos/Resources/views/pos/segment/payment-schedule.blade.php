@php
    // Kept outside .pos-pay-who: a tap anywhere in that block opens the address list.
    $scheduleDate = $data->ongkir_date ? substr((string) $data->ongkir_date, 0, 10) : '';
    $scheduleTime = $data->ongkir_time ? substr((string) $data->ongkir_time, 0, 5) : '';
    $scheduleDateLabel = $scheduleDate !== '' ? \Carbon\Carbon::parse($scheduleDate)->locale('id')->translatedFormat('D, d M Y') : '';
@endphp
@if ($isDraftLike)
    {{-- Always shown; locked while the order is picked up in the shop (nothing is delivered). --}}
    <div class="pos-pay-schedule{{ $isPickup ? ' is-locked' : '' }}" id="pay_schedule" :class="{ 'is-locked': isPickup }"
        data-date="{{ $scheduleDate }}" data-time="{{ $scheduleTime }}" data-today="{{ now()->toDateString() }}">
        <span class="pos-pay-label" id="pay_schedule_label">JADWAL PENGIRIMAN</span>
        <div class="pos-pay-schedule__anchor">
        <div class="pos-pay-schedule__fields">
            <button type="button" class="pos-pay-schedule__field{{ $scheduleDate === '' ? ' is-empty' : '' }}" data-schedule-open="date" @disabled($isPickup) aria-haspopup="dialog" aria-expanded="false" aria-controls="pay_schedule_calendar" :disabled="loading || retryPending || isPickup">
                <span><i class="ph ph-calendar-blank" aria-hidden="true"></i><span class="visually-hidden">Tanggal: </span><span data-schedule-date-value>{{ $scheduleDateLabel ?: 'Tanggal' }}</span></span>
            </button>
            {{-- The colon is plain text between two boxes, so it is always there and cannot be edited. --}}
            <div class="pos-pay-schedule__field pos-pay-schedule__time" data-schedule-time-field role="group" aria-label="Jam pengiriman">
                <span><i class="ph ph-clock" aria-hidden="true"></i>
                    <input type="text" @disabled($isPickup) data-schedule-hour value="{{ substr($scheduleTime, 0, 2) }}" placeholder="hh" aria-label="Jam" inputmode="numeric" maxlength="5" autocomplete="off" aria-describedby="pay_schedule_error" :disabled="loading || retryPending || isPickup"><b aria-hidden="true">:</b><input type="text" @disabled($isPickup) data-schedule-minute value="{{ substr($scheduleTime, 3, 2) }}" placeholder="mm" aria-label="Menit" inputmode="numeric" maxlength="2" autocomplete="off" aria-describedby="pay_schedule_error" :disabled="loading || retryPending || isPickup">
                </span>
            </div>
        </div>
        {{-- Opens under the fields, like the courier list; a tap on a day saves it. --}}
        <div class="pos-schedule-pop" id="pay_schedule_calendar" data-schedule-pop role="dialog" aria-label="Pilih tanggal pengiriman" hidden>
            <div class="pos-schedule-pop__quick" data-schedule-quick></div>
            <div class="pos-schedule-pop__month"><strong data-schedule-month></strong><span>
                <button type="button" data-schedule-prev aria-label="Bulan sebelumnya"><i class="ph-bold ph-caret-left" aria-hidden="true"></i></button>
                <button type="button" data-schedule-next aria-label="Bulan berikutnya"><i class="ph-bold ph-caret-right" aria-hidden="true"></i></button>
            </span></div>
            <div class="pos-schedule-pop__grid" data-schedule-grid></div>
            <p class="pos-schedule-pop__error" data-schedule-error role="alert" hidden></p>
            <button type="button" class="pos-schedule-pop__clear" data-schedule-clear>Kosongkan tanggal</button>
        </div>
        </div>
        <p class="pos-pay-schedule__hint" id="pay_schedule_error" data-schedule-time-error role="alert" hidden></p>

    </div>
@elseif ($data->courier && $scheduleDate !== '')
    <div class="pos-pay-schedule">
        <span class="pos-pay-label">JADWAL PENGIRIMAN</span>
        <div class="pos-pay-readonly"><span>{{ trim($scheduleDateLabel . ' ' . $scheduleTime) }}</span></div>
    </div>
@endif
