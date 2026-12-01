<?php

// EA-3 (E-06): "sent" is the one answer to every reset request, whether or not the address has an account and whether
// or not the mail server took the message, so it says what to do when nothing arrives. The other lines are Laravel's.
return [
    'reset' => 'Your password has been reset.',
    'sent' => 'If an account uses that address, a reset link is on its way. If nothing arrives in a few minutes, try again later.',
    'throttled' => 'Please wait before retrying.',
    'token' => 'This password reset token is invalid.',
    'user' => "We can't find a user with that email address.",
];
