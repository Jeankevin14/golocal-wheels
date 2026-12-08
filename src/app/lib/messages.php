<?php
/* Ready-made WhatsApp messages used in the admin panel.
   To change the wording, edit the text below (*word* shows as bold in WhatsApp). */
defined('GLW') or exit;

/** GoLocal Wheels official phone / WhatsApp number. */
const GLW_PHONE = '+91 99440 24999';

/** Written to a shop's notes when the intro message is opened, so you can see who was contacted. */
const WA_INTRO_NOTE = '💬 WhatsApp intro message sent.';

/** First WhatsApp message to a shop, PG/hostel or two-wheeler owner. */
function shop_intro_message(): string {
    return "👋 Hello! Welcome to GoLocalWheels!\n\n"
        . "🚀 Turn Your Existing Business into a New Income Opportunity in 2027!\n\n"
        . "Are you a PG owner, Hostel operator or two-wheeler owner?\n\n"
        . "🤝 Partner with GoLocalWheels and unlock additional earning opportunities through two-wheeler rentals.\n\n"
        . "Our Partnership Models:\n"
        . "✅ Rental Partnership\n"
        . "✅ Subscription Model\n"
        . "✅ Joint Venture\n\n"
        . "Let's explore how we can grow together!\n\n"
        . "Just reply with a number:\n\n"
        . "1️⃣ I own a PG / Hostel\n"
        . "2️⃣ I own Two-Wheelers\n"
        . "3️⃣ I am interested in a Business Partnership\n"
        . "4️⃣ I want to know more\n\n"
        . "📞 Call / WhatsApp: " . GLW_PHONE . "\n"
        . "🌐 https://golocalwheels.com\n\n"
        . "GoLocalWheels – Your Business, More Opportunities!";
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
