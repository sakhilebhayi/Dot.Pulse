{{-- Plain text part: values are written as they are. Escaping them as HTML turned `&` in the signed unsubscribe link into `&amp;`, which breaks the signature. --}}
{!! $digest['subject'] !!}

{!! $digest['intro'] !!}

@if (! empty($digest['waiting']))
WAITING FOR YOU
@foreach ($digest['waiting'] as $note)
{!! $note['title'] !!}{!! $note['count'] > 1 ? ' ('.$note['count'].')' : '' !!}
@if ($note['body'] !== ''){!! $note['body'] !!}
@endif
{!! $note['url'] !!}

@endforeach
@if (($digest['waiting_more'] ?? 0) > 0)
{!! $digest['waiting_more'] !!} more in your notifications on Pulse.

@endif
@if (! empty($digest['items']))
NEW ON THE FLOOR

@endif
@endif
@foreach ($digest['items'] as $item)
{!! strtoupper($item['kind_label']) !!}{!! $item['place'] ? ' - '.$item['place'] : '' !!}
{!! $item['title'] !!}
@if ($item['from'])From {!! $item['from'] !!}
@endif
Why you are seeing this: {!! $item['reason'] !!}
{!! $item['url'] !!}

@endforeach
@if ($digest['more'] > 0)
{!! $digest['more'] !!} more {!! $digest['more'] === 1 ? 'match is' : 'matches are' !!} waiting on the Floor.

@endif
Open the Floor: {!! $digest['floor_url'] !!}

You get this because you asked for a digest. It is only sent when there is something real in it.
Change how often: {!! $digest['manage_url'] !!}
Stop the digest: {!! $digest['unsubscribe_url'] !!}
