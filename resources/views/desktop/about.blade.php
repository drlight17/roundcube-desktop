@extends('layouts.app')

@section('title', 'Roundcube Desktop :: ' . __('app.about.page_title'))

@section('content')
    <div class="page">
        <div class="topbar">
            <span class="spacer"></span>
            <a class="btn small" href="{{ route('desktop.home') }}">{{ __('app.back_to_mail') }}</a>
        </div>

        @include('desktop.partials.about-panel', ['update' => $update ?? null])
    </div>

@endsection
