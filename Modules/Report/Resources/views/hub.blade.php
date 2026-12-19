@extends('template.root')

@section('title', 'Laporan')
@section('page-title', 'Laporan')
@section('page-breadcrumb')
    <span>Laporan</span>
@endsection

@section('content')
    <style>
        .erp-report-list {
            --report-ink: #202b3b;
            --report-muted: #9aa3b2;
            --report-line: #e7eaf0;
            display: flex;
            width: 100%;
            min-height: calc(100dvh - 58px);
            flex-direction: column;
            align-items: center;
            gap: 16px;
            padding: 24px 16px calc(110px + env(safe-area-inset-bottom));
            background: #f7f8fa;
            color: var(--report-ink);
            font-family: 'Plus Jakarta Sans', sans-serif;
        }
        .erp-report-card {
            width: min(100%, 768px);
            overflow: hidden;
            border: 1px solid #f0f1f4;
            border-radius: 22px;
            background: #fff;
            box-shadow: 0 8px 28px rgba(28, 39, 56, .035);
        }
        .erp-report-row {
            display: flex;
            min-height: 52px;
            align-items: center;
            gap: 14px;
            padding: 0 16px;
            color: #273142;
            text-decoration: none;
        }
        a.erp-report-row:active { background: #f7f8fa; }
        a.erp-report-row:focus-visible { outline: 2px solid #0b595b; outline-offset: -2px; }
        .erp-report-row + .erp-report-row { border-top: 1px solid var(--report-line); }
        .erp-report-label { flex: 1; font-size: 14px; font-weight: 600; }
        .erp-report-value { color: var(--report-muted); font-size: 13px; }
        .erp-report-chevron { color: #9aa3b2; font-size: 19px; }
        .erp-report-row.is-locked { cursor: default; }
        .erp-report-row.is-locked .erp-report-label { color: var(--report-muted); }
        .erp-report-empty { padding: 28px 16px; text-align: center; color: #737d8d; font-size: 13px; }
        /* Phone: the card fills the screen down to the dock, with one 20px gap on every side. */
        @media (max-width: 767.98px) {
            .erp-ui .erp-shell .erp-main:has(.erp-report-list) { padding-bottom: 0; }
            #kt_content_container:has(.erp-report-list) { display: flex; flex-direction: column; }
            .erp-report-list {
                width: calc(100% + 24px);
                min-height: 0;
                flex: 1 0 auto;
                margin: 0 -12px;
                /* 100px = dock (16 + 64) + 20px. */
                padding: 20px 20px calc(100px + env(safe-area-inset-bottom));
            }
            .erp-report-card { flex: 1 0 auto; }
            /* Same density as the Kasir / POS list: 46px rows, small type. */
            .erp-report-row { min-height: 46px; gap: 10px; padding: 0 14px; }
            .erp-report-label { font-size: 12px; }
            .erp-report-value { font-size: 10px; }
            .erp-report-chevron { font-size: 16px; }
        }
        @media (min-width: 768px) {
            .erp-report-row { min-height: 62px; padding: 0 24px; }
            .erp-report-label { font-size: 17px; }
            .erp-report-value { font-size: 15px; }
        }
    </style>

    <section class="erp-report-list" aria-label="Daftar laporan">
        <div class="erp-report-card">
            @forelse ($reports as $report)
                @if ($report['locked'])
                    <div class="erp-report-row is-locked" aria-disabled="true">
                        <span class="erp-report-label">{{ $report['label'] }}</span>
                        <span class="erp-report-value">Belum dibuka</span>
                    </div>
                @else
                    <a href="{{ $report['url'] }}" class="erp-report-row">
                        <span class="erp-report-label">{{ $report['label'] }}</span>
                        <i class="ph ph-caret-right erp-report-chevron" aria-hidden="true"></i>
                    </a>
                @endif
            @empty
                <p class="erp-report-empty">Anda belum punya izin untuk membuka laporan.</p>
            @endforelse
        </div>
    </section>
@endsection
