<?php

namespace Modules\Vendor\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Mail;
use Modules\Vendor\Emails\VendorWelcomeMail;
use Modules\Vendor\Models\Vendor;

class SendVendorWelcomeEmail implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(
        public Vendor $vendor
    ) {}

    public function handle(): void
    {
        $email = $this->vendor->email ?: $this->vendor->user?->email;
        if ($email) {
            Mail::to($email)->send(new VendorWelcomeMail($this->vendor));
        }
    }
}
