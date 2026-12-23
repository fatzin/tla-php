<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use TlaPhp\Php\Model;

class Welcome extends Mailable
{
    public function content(): Content
    {
        Model::record('mail built', 'welcome');

        return new Content(htmlString: '<p>Welcome</p>');
    }
}
