// Exercise the shared real owner/phone journey with trip intent and the isolated
// notification transport, retaining the ordinary sharing journey as regression.
process.env.VP3_PHONE_TRIP_STATUS='1';
await import('./phone-owner-location-browser-v1.mjs');
