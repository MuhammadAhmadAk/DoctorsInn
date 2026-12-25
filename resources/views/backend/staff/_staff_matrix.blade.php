@php
    $matrixDisabled = $matrixDisabled ?? false;
@endphp
<div class="table-responsive rbac-matrix-wrap">
    <table class="table table-sm align-middle mb-0 rbac-matrix" data-matrix-table="{{ $matrixKey }}">
        <thead>
            <tr>
                <th style="min-width: 190px;">Module</th>
                @foreach ($actionColumns as $columnKey => $columnLabel)
                    <th class="text-center">{{ $columnLabel }}</th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            @foreach ($modules as $moduleKey => $module)
                <tr>
                    <td>
                        <div class="fw-semibold text-dark">{{ $module['label'] ?? ucfirst($moduleKey) }}</div>
                        <div class="rbac-muted">{{ $module['description'] ?? '' }}</div>
                    </td>
                    @foreach ($actionColumns as $columnKey => $columnLabel)
                        <td class="text-center">
                            @if (array_key_exists($columnKey, $module['actions'] ?? []))
                                @php
                                    $permission = $moduleKey . '.' . $columnKey;
                                    $mode = $overrides[$permission] ?? 'inherit';
                                    $help = $catalog[$permission] ?? $permission;
                                @endphp
                                <select
                                    class="form-select form-select-sm rbac-override-select mx-auto"
                                    name="overrides[{{ $permission }}]"
                                    data-permission="{{ $permission }}"
                                    aria-label="{{ $help }}"
                                    title="{{ $help }}"
                                    @disabled($matrixDisabled)
                                >
                                    <option value="inherit" @selected($mode === 'inherit')>Inherit</option>
                                    <option value="grant" @selected($mode === 'grant')>Grant</option>
                                    <option value="deny" @selected($mode === 'deny')>Deny</option>
                                </select>
                            @else
                                <span class="rbac-dash">—</span>
                            @endif
                        </td>
                    @endforeach
                </tr>
            @endforeach
        </tbody>
    </table>
</div>
