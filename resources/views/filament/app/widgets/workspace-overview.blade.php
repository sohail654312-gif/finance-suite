<x-filament-widgets::widget>
    <div class="ce-overview">
        <section class="ce-overview-hero" aria-labelledby="ce-workspace-heading">
            <p class="ce-overview-kicker">{{ __('Accounting workspace') }}</p>
            <h2 id="ce-workspace-heading">{{ $workspace ?? __('Finance Suite') }}</h2>
            <p>{{ __('Review invoices, supplier bills, bank statements and ledger activity.') }}</p>
            @if (config('finance-suite.demo'))
                <span class="ce-demo">{{ __('Demo workspace · Sample data only') }}</span>
            @endif
        </section>

        @if ($workspace === null)
            <p class="ce-overview-empty">{{ __('Select an active workspace to see its records.') }}</p>
        @else
            @if ($stats !== [])
                <section aria-labelledby="ce-stats-heading">
                    <h3 class="ce-overview-title" id="ce-stats-heading">{{ __('Workspace activity') }}</h3>
                    <dl class="ce-overview-row">
                        @foreach ($stats as $stat)
                            <div class="ce-overview-tile">
                                <dt>{{ __($stat['label']) }}</dt>
                                <dd><strong>{{ number_format($stat['value']) }}</strong></dd>
                                <dd><p>{{ __($stat['period']) }}</p></dd>
                            </div>
                        @endforeach
                    </dl>
                </section>
            @endif
            @if ($shortcuts !== [])
                <nav aria-labelledby="ce-shortcuts-heading">
                    <h3 class="ce-overview-title" id="ce-shortcuts-heading">{{ __('Quick links') }}</h3>
                    <div class="ce-overview-row">
                        @foreach ($shortcuts as $shortcut)
                            <a class="ce-overview-link" href="{{ $shortcut['url'] }}">
                                <strong>{{ __($shortcut['label']) }}</strong>
                                <span>{{ __($shortcut['detail']) }}</span>
                            </a>
                        @endforeach
                    </div>
                </nav>
            @endif
        @endif
    </div>
</x-filament-widgets::widget>
