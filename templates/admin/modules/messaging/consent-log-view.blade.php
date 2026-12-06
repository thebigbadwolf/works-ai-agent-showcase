<?php defined('ABSPATH') || exit; ?>
{{-- templates/admin/modules/messaging/consent-log-view.blade.php --}}
{{-- Copyright (c) 2026 The Solo Software Group --}}
{{--
    Read-only detail for one consent event.

    Everything a complaint has to be answered with: what was
    consented to, how it was captured, the address and browser
    behind it, and the disclosure text that was on screen at the
    time. Computed values come from
    ConsentLogViewController::afterModelLoaded().
--}}

@extends('admin.layouts.admin')

@section('page-header')
    <x-tssg.admin-header
        page-type="edit"
        :title="$model->getTitle()"
        subtitle="Consent Record"
        :model="$model"
        :list-url="$listUrl ?? null"
        :is-deleted="false"
    />
@endsection

@section('content')

    <div id="poststuff">
        <div id="post-body" class="metabox-holder columns-2">

            <div id="post-body-content">

                <div class="section">
                    <h3 class="section-title">Consent Details</h3>

                    <div class="tssg-log-status-row">
                        <span class="tssg-badge {{ $model->eventBadgeClass() }}">
                            {{ $model->eventLabel() }}
                        </span>
                        <span class="tssg-badge">{{ $model->typeLabel() }}</span>
                    </div>

                    <div class="tssg-log-field">
                        <label class="field-label"><strong>Subject</strong></label>
                        <div class="tssg-log-value">
                            @if($subject['url'])
                                <a href="{!! esc_url($subject['url']) !!}">{{ $subject['label'] }}</a>
                            @else
                                <span class="{{ $subject['deleted'] ? 'tssg-muted' : '' }}">
                                    {{ $subject['label'] }}
                                </span>
                            @endif
                            <span class="field-hint">{{ $model->subjectLabel() }}</span>
                        </div>
                    </div>

                    @if($model->contactPoint() !== '')
                        <div class="tssg-log-field">
                            <label class="field-label"><strong>Consented for</strong></label>
                            <div class="tssg-log-value">{{ $model->contactPoint() }}</div>
                        </div>
                    @endif

                    <div class="tssg-log-field">
                        <label class="field-label">
                            <strong>How it was captured</strong>
                        </label>
                        <div class="tssg-log-value">{{ $model->methodLabel() }}</div>
                    </div>

                    @if($model->disclosure_text)
                        <div class="tssg-log-field">
                            <label class="field-label">
                                <strong>Disclosure shown</strong>
                                <span class="field-hint">as it read at the time</span>
                            </label>
                            <div class="tssg-log-value tssg-log-body-text">
                                {{ $model->disclosure_text }}
                            </div>
                        </div>
                    @endif
                </div>

            </div>

            <div id="postbox-container-1" class="postbox-container">

                <div class="tssg-sidebar-panel tssg-info-panel">
                    <div class="tssg-sidebar-panel-body">
                        <h3 class="tssg-sidebar-panel-title">Info</h3>

                        <div class="tssg-info-grid">

                            <div class="tssg-info-item">
                                <span class="tssg-info-label">Occurred</span>
                                <span class="tssg-info-value">{{ $occurredAtLabel ?: '--' }}</span>
                            </div>

                            @if($model->ip)
                                <div class="tssg-info-item">
                                    <span class="tssg-info-label">IP address</span>
                                    <span class="tssg-info-value tssg-mono">{{ $model->ip }}</span>
                                </div>
                            @endif

                            @if($model->user_agent)
                                <div class="tssg-info-item">
                                    <span class="tssg-info-label">Browser</span>
                                    <span class="tssg-info-value">{{ $model->user_agent }}</span>
                                </div>
                            @endif

                            @if($model->reference)
                                <div class="tssg-info-item">
                                    <span class="tssg-info-label">Reference</span>
                                    <span class="tssg-info-value tssg-mono">{{ $model->reference }}</span>
                                </div>
                            @endif

                            @if($actorLabel !== '')
                                <div class="tssg-info-item">
                                    <span class="tssg-info-label">Recorded by</span>
                                    <span class="tssg-info-value">{{ $actorLabel }}</span>
                                </div>
                            @endif

                            <div class="tssg-info-item">
                                <span class="tssg-info-label">Logged</span>
                                <span class="tssg-info-value">{{ $loggedAtLabel ?: '--' }}</span>
                            </div>

                        </div>
                    </div>
                </div>

            </div>

        </div>
    </div>

@endsection
