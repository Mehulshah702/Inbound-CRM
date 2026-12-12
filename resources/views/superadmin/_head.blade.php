<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title ?? 'Super admin' }} · Pilot Business Suite</title>
    <script>(function(){var t;try{t=localStorage.getItem('pilot-theme')}catch(e){}if(t!=='light'&&t!=='dark'){t=window.matchMedia&&matchMedia('(prefers-color-scheme: light)').matches?'light':'dark'}document.documentElement.dataset.theme=t})();</script>
    <link rel="stylesheet" href="{{ asset('assets/pilot.css') }}?v=18">
    <link rel="stylesheet" href="{{ asset('assets/design.css') }}?v=7">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="pilot-ping" content="{{ route('session.ping') }}">
    <script src="{{ asset('assets/session.js') }}?v=1"></script>
</head>
