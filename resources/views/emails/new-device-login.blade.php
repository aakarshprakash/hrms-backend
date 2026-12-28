@component('mail::message')
# New sign-in to your PeopleNex account

Hi {{ $name }},

@if ($firstSignIn ?? false)
Your PeopleNex account was just signed in to.
@else
Your PeopleNex account was just signed in to from a device we haven't seen recently.
@endif

@component('mail::panel')
**Device:** {{ $device }}<br>
**IP address:** {{ $ip }}<br>
**Time:** {{ $at }}
@endcomponent

If this was you, you can ignore this email.

@if ($firstSignIn ?? false)
If it wasn't you, contact your HR team or administrator straight away.
@else
If it wasn't, change your password now and use **Sign out all other devices** on the Security page, and let your HR team or administrator know.
@endif

Thanks,<br>
{{ config('app.name') }}
@endcomponent
