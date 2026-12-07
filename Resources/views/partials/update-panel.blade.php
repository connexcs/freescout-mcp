@php($mcpUpdate = \Modules\McpServer\Upgrade\UpgraderFactory::panel()->view())
@php($mcpState = $mcpUpdate['status']['state'])
<h3 class="subheader">{{ __('Module Updates') }}</h3>

<div class="form-horizontal margin-bottom" id="mcpserver-update">
    <div class="form-group">
        <label class="col-sm-3 control-label">{{ __('Module Version') }}</label>
        <div class="col-sm-7">
            <p class="form-control-static">
                <strong>{{ $mcpUpdate['installed'] ?? __('unknown') }}</strong>
                &nbsp;&nbsp;
                <a href="#" class="btn btn-default btn-xs mcpserver-check-trigger" data-loading-text="{{ __('Checking') }}…">{{ __('Check for updates') }}</a>
                @if ($mcpUpdate['checked_at'])
                    <small class="text-help">&nbsp;{{ __('checked :when', ['when' => \Carbon\Carbon::createFromTimestamp($mcpUpdate['checked_at'])->diffForHumans()]) }}</small>
                @endif
            </p>

            @if ($mcpUpdate['error'])
                <div class="text-danger margin-top">{{ $mcpUpdate['error'] }}</div>
            @endif

            @if ($mcpUpdate['update_available'])
                <div class="alert alert-warning alert-module-update">
                    {{ __('A new version is available') }}: <strong>{{ $mcpUpdate['latest'] }}</strong>
                    @if ($mcpUpdate['page_url'])
                        (<a href="{{ $mcpUpdate['page_url'] }}" target="_blank" rel="noopener noreferrer">{{ __('View details') }}</a>)
                    @endif
                    @if ($mcpUpdate['can_start'])
                        <a href="" class="btn btn-default btn-sm mcpserver-update-trigger margin-left-10" data-loading-text="{{ __('Updating') }}…"><i class="glyphicon glyphicon-refresh"></i> {{ __('Update Now') }}</a>
                    @endif
                </div>
                @if (!$mcpUpdate['can_start'] && $mcpUpdate['blocked_reason'])
                    <p class="help-block">{{ $mcpUpdate['blocked_reason'] }}</p>
                @endif
                @if ($mcpUpdate['notes'] !== '')
                    <pre class="margin-top-10" style="white-space: pre-wrap; max-height: 260px; overflow: auto;">{{ $mcpUpdate['notes'] }}</pre>
                @endif
                <p class="help-block">{{ __('The update runs in the queue worker and replaces the module files. It does not back up the database. FreeScout is temporarily unavailable during the critical update phase. Failed or interrupted migrations may leave new code installed and require administrator recovery; database changes are never rolled back automatically.') }}</p>
            @endif
        </div>
    </div>

    <div class="form-group @if ($mcpState === 'idle') hidden @endif" id="mcpserver-update-status">
        <label class="col-sm-3 control-label">{{ __('Last Update') }}</label>
        <div class="col-sm-7">
            @if (in_array($mcpState, ['queued', 'running'], true))
                <div class="alert alert-info alert-narrow">
                    {{ $mcpState === 'queued' ? __('Update queued, waiting for the queue worker') : __('Updating') }}…
                    @if ($mcpUpdate['status']['by'] !== '') <small>({{ __('requested by :name', ['name' => $mcpUpdate['status']['by']]) }})</small> @endif
                </div>
            @elseif ($mcpState === 'succeeded')
                <div class="alert alert-success alert-narrow">
                    {{ __('Updated') }}@if ($mcpUpdate['status']['to'] !== '' && $mcpUpdate['status']['from'] !== $mcpUpdate['status']['to']): {{ $mcpUpdate['status']['from'] }} &rarr; {{ $mcpUpdate['status']['to'] }}@endif
                    {{ $mcpUpdate['status']['message'] }}
                </div>
            @elseif ($mcpState === 'failed')
                <div class="alert alert-danger alert-narrow">{{ $mcpUpdate['status']['message'] }}</div>
            @endif
            @if (count($mcpUpdate['status']['log']))
                <pre style="max-height: 200px; overflow: auto;">{{ implode("\n", $mcpUpdate['status']['log']) }}</pre>
            @endif
        </div>
    </div>
</div>

@section('javascript')
    @parent
    $('.mcpserver-check-trigger').click(function(e) {
        var button = $(this);
        button.button('loading');
        fsAjax(
            {},
            {!! json_encode(route('mcpserver.update.check'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!},
            function(response) {
                if (isAjaxSuccess(response)) {
                    if (typeof(response.new_version_available) != "undefined" && response.new_version_available) {
                        window.location.href = '';
                    } else {
                        showAjaxResult(response);
                        button.button('reset');
                    }
                } else {
                    showAjaxError(response);
                    button.button('reset');
                }
            }, true
        );
        e.preventDefault();
    });

    $('.mcpserver-update-trigger').click(function(e) {
        var button = $(this);
        showModalConfirm(
            '<span class="text-danger"><i class="glyphicon glyphicon-exclamation-sign"></i> ' +
            {!! json_encode(__('Update the MCP Server module? Make sure you have a recent database backup: the update does not back up the database. FreeScout will be temporarily unavailable during the update. If it is interrupted, administrator recovery may be needed.'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!} +
            '</span>',
            'confirm-mcpserver-update',
            {
                on_show: function(modal) {
                    modal.children().find('.confirm-mcpserver-update:first').click(function(e) {
                        button.button('loading');
                        modal.modal('hide');
                        fsAjax(
                            {confirm_backup: 1},
                            {!! json_encode(route('mcpserver.update.start'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!},
                            function(response) {
                                if (isAjaxSuccess(response)) {
                                    showAjaxResult(response);
                                    window.location.href = '';
                                } else {
                                    showAjaxError(response, true);
                                    button.button('reset');
                                }
                            }, true,
                            function() {
                                showFloatingAlert('error', Lang.get("messages.ajax_error"), true);
                                ajaxFinish();
                            }
                        );
                    });
                }
            },
            {!! json_encode(__('Update'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!}
        );
        e.preventDefault();
    });

    @if ($mcpUpdate['busy'])
        (function() {
            var failures = 0;
            var timer = setInterval(function() {
                $.getJSON({!! json_encode(route('mcpserver.update.status'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!}).done(function(data) {
                    failures = 0;
                    if (!data.busy) {
                        clearInterval(timer);
                        window.location.href = '';
                    }
                }).fail(function() {
                    // The app can be briefly unavailable while the files are swapped; keep trying.
                    if (++failures > 450) {
                        clearInterval(timer);
                        showFloatingAlert('error', {!! json_encode(__('Update status remains unavailable. Check server logs and the documented upgrade recovery procedure.'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!}, true);
                    }
                });
            }, 4000);
        })();
    @endif
@endsection
