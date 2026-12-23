<?php

namespace App\Mail;

use Carbon\CarbonInterface;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** "New sign-in to your account": sent on a first-ever login, or one from an unfamiliar device and IP. */
class NewDeviceLoginMail extends Mailable
{
    public function __construct(public string $name, public string $device, public string $ip, public CarbonInterface $at, public bool $firstSignIn = false)
    {
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'New sign-in to your PeopleNex account');
    }

    public function content(): Content
    {
        return new Content(markdown: 'emails.new-device-login', with: [
            'name' => $this->name,
            'device' => $this->device,
            'ip' => $this->ip,
            'at' => $this->at->copy()->timezone(config('app.timezone'))->format('d M Y, h:i A T'),
            'firstSignIn' => $this->firstSignIn,
        ]);
    }
}
