<?php
/* Ready-made WhatsApp messages used in the admin panel.
   To change the wording, edit the text below (*word* shows as bold in WhatsApp). */
defined('GLW') or exit;

/** Written to a shop's notes when the intro message is opened, so you can see who was contacted. */
const WA_INTRO_NOTE = '💬 WhatsApp intro message sent.';

/** First message to a rental shop, asking to list it on GoLocal Wheels. */
function shop_intro_message(): string {
    return "Hello, good day!\n\n"
        . "This is *John from GoLocal Wheels* (golocalwheels.com). We're building an online platform that helps tourists in Puducherry and Chennai find and book rental bikes and scooters from trusted local shops.\n\n"
        . "We'd like to *list your shop on our website*. Tourists will be able to see your bikes, prices and location on our map, and send booking requests directly to you.\n\n"
        . "To get started, could you please share:\n"
        . "1. Your bike and scooter models\n"
        . "2. Rent per day (and per hour, if any)\n"
        . "3. Security deposit\n"
        . "4. Your shop timings\n\n"
        . "If you have any questions, feel free to reply here or call me on *+91 98436 44657*.\n\n"
        . "Thank you,\n"
        . "*John*\n"
        . "GoLocal Wheels\n"
        . "golocalwheels.com";
}

/**
 * WhatsApp number (with 91) for an Indian mobile number, or '' when the number
 * looks like a landline (landlines have no WhatsApp – call them instead).
 */
function wa_number(string $phone): string {
    $d = digits($phone);
    if (strlen($d) === 12 && substr($d, 0, 2) === '91') $d = substr($d, 2);
    elseif (strlen($d) === 11 && $d[0] === '0') $d = substr($d, 1);
    return preg_match('/^[6-9]\d{9}$/', $d) ? '91' . $d : '';
}
