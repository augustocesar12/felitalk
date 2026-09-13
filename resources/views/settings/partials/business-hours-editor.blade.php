@php
    $editorId = $editorId ?? 'business-hours-editor';
    $fieldPrefix = $fieldPrefix ?? 'business_hours';
    $closedKey = $closedKey ?? 'is_unavailable';
    $startKey = $startKey ?? 'starts_at';
    $endKey = $endKey ?? 'ends_at';
    $closedLabel = $closedLabel ?? 'Indisponivel';
    $startLabel = $startLabel ?? 'Inicio';
    $endLabel = $endLabel ?? 'Fim';
@endphp

<div class="schedule-editor" id="{{ $editorId }}" data-field-prefix="{{ $fieldPrefix }}" data-closed-key="{{ $closedKey }}" data-start-key="{{ $startKey }}" data-end-key="{{ $endKey }}">
    <div class="schedule-toolbar">
        <div>
            <strong>Disponibilidade semanal</strong>
            <span>Edite apenas os dias que forem diferentes.</span>
        </div>
        <button type="button" class="btn-outline-erpro js-schedule-weekday-preset">
            <i class="bi bi-lightning-charge"></i> Aplicar seg-sex, 08h-18h
        </button>
    </div>

    <div class="schedule-list">
        @foreach($weekDays as $day => $label)
            @php
                $row = $businessHours[$day] ?? [$closedKey => false, 'intervals' => []];
                $intervals = old("{$fieldPrefix}.{$day}.intervals", $row['intervals'] ?? []);
                if (empty($intervals)) {
                    $intervals = [[$startKey => null, $endKey => null]];
                }
                $isClosed = (string) old(
                    "{$fieldPrefix}.{$day}.{$closedKey}",
                    !empty($row[$closedKey]) ? '1' : '0'
                ) === '1';
            @endphp
            <div class="schedule-day js-schedule-day" data-day="{{ $day }}">
                <div class="schedule-day-name">{{ $label }}</div>

                <div class="schedule-intervals js-schedule-intervals">
                    @foreach($intervals as $index => $interval)
                        <div class="schedule-interval js-schedule-interval">
                            <label>
                                <span>{{ $startLabel }}</span>
                                <input type="time" name="{{ $fieldPrefix }}[{{ $day }}][intervals][{{ $index }}][{{ $startKey }}]" class="form-control-erpro js-schedule-start" value="{{ $interval[$startKey] ?? null }}">
                            </label>
                            <span class="schedule-time-separator">ate</span>
                            <label>
                                <span>{{ $endLabel }}</span>
                                <input type="time" name="{{ $fieldPrefix }}[{{ $day }}][intervals][{{ $index }}][{{ $endKey }}]" class="form-control-erpro js-schedule-end" value="{{ $interval[$endKey] ?? null }}">
                            </label>
                            <button type="button" class="schedule-icon-button js-schedule-remove" title="Remover periodo" aria-label="Remover periodo">
                                <i class="bi bi-trash"></i>
                            </button>
                        </div>
                    @endforeach
                </div>

                <div class="schedule-day-actions">
                    <button type="button" class="schedule-icon-button js-schedule-add" title="Adicionar outro periodo" aria-label="Adicionar outro periodo">
                        <i class="bi bi-plus-lg"></i>
                    </button>
                    <input type="hidden" name="{{ $fieldPrefix }}[{{ $day }}][{{ $closedKey }}]" value="0">
                    <label class="schedule-closed-toggle">
                        <input type="checkbox" class="js-schedule-closed" name="{{ $fieldPrefix }}[{{ $day }}][{{ $closedKey }}]" value="1" @checked($isClosed)>
                        <span>{{ $closedLabel }}</span>
                    </label>
                </div>
            </div>
        @endforeach
    </div>
</div>

@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', function () {
    const editor = document.getElementById(@json($editorId));
    if (!editor || editor.dataset.ready === '1') return;
    editor.dataset.ready = '1';

    const prefix = editor.dataset.fieldPrefix;
    const closedKey = editor.dataset.closedKey;
    const startKey = editor.dataset.startKey;
    const endKey = editor.dataset.endKey;

    const refreshDay = (dayRow) => {
        const isClosed = dayRow.querySelector('.js-schedule-closed')?.checked ?? false;
        dayRow.classList.toggle('is-closed', isClosed);
        dayRow.querySelectorAll('input[type="time"]').forEach((input) => input.disabled = isClosed);
        const addButton = dayRow.querySelector('.js-schedule-add');
        if (addButton) addButton.disabled = isClosed;
    };

    const intervalMarkup = (day, index) => `
        <div class="schedule-interval js-schedule-interval">
            <label><span>{{ $startLabel }}</span><input type="time" name="${prefix}[${day}][intervals][${index}][${startKey}]" class="form-control-erpro js-schedule-start"></label>
            <span class="schedule-time-separator">ate</span>
            <label><span>{{ $endLabel }}</span><input type="time" name="${prefix}[${day}][intervals][${index}][${endKey}]" class="form-control-erpro js-schedule-end"></label>
            <button type="button" class="schedule-icon-button js-schedule-remove" title="Remover periodo" aria-label="Remover periodo"><i class="bi bi-trash"></i></button>
        </div>`;

    editor.addEventListener('click', function (event) {
        const addButton = event.target.closest('.js-schedule-add');
        if (addButton) {
            const dayRow = addButton.closest('.js-schedule-day');
            const container = dayRow.querySelector('.js-schedule-intervals');
            const index = container.querySelectorAll('.js-schedule-interval').length;
            container.insertAdjacentHTML('beforeend', intervalMarkup(dayRow.dataset.day, index));
            return;
        }

        const removeButton = event.target.closest('.js-schedule-remove');
        if (removeButton) {
            const container = removeButton.closest('.js-schedule-intervals');
            const interval = removeButton.closest('.js-schedule-interval');
            if (container.querySelectorAll('.js-schedule-interval').length === 1) {
                interval.querySelectorAll('input[type="time"]').forEach((input) => input.value = '');
            } else {
                interval.remove();
            }
            return;
        }

        if (event.target.closest('.js-schedule-weekday-preset')) {
            editor.querySelectorAll('.js-schedule-day').forEach((dayRow) => {
                const day = Number(dayRow.dataset.day);
                const closed = day === 0 || day === 6;
                const toggle = dayRow.querySelector('.js-schedule-closed');
                toggle.checked = closed;

                const intervals = dayRow.querySelectorAll('.js-schedule-interval');
                intervals.forEach((interval, index) => {
                    if (index > 0) interval.remove();
                });
                const first = dayRow.querySelector('.js-schedule-interval');
                first.querySelector('.js-schedule-start').value = closed ? '' : '08:00';
                first.querySelector('.js-schedule-end').value = closed ? '' : '18:00';
                refreshDay(dayRow);
            });
        }
    });

    editor.addEventListener('change', function (event) {
        if (event.target.matches('.js-schedule-closed')) {
            refreshDay(event.target.closest('.js-schedule-day'));
        }
    });

    editor.querySelectorAll('.js-schedule-day').forEach(refreshDay);
});
</script>
@endpush
