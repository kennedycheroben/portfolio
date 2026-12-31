# Portfolio booking calendar setup

The portfolio's public booking page is `/book`. It embeds a Calendly event type; Calendly owns live availability, booking records, reminders, cancellations and rescheduling. Google Calendar is connected to Calendly, not directly to the PHP application.

## 1. Configure the scheduling provider

1. Sign in to the Calendly account that will own bookings.
2. Create a one-to-one event type named **Portfolio consultation**.
3. Set the event duration to **45 minutes**. The duration label in the portfolio is informational; the event type in Calendly is the source of truth.
4. Set the event timezone to **Africa/Nairobi** (EAT), and confirm the availability windows you want clients to see.
5. Connect the Google Calendar account you use for work.
6. In Calendly's calendar connection settings, select the calendars Calendly should check for conflicts and the calendar where new bookings should be added.
7. Review the booking form fields and notifications. Collect the invitee's name, email, project or meeting purpose, and an optional message.
8. Copy the public URL for the 45-minute event type.

Do not publish a general scheduling URL unless it points to the intended 45-minute event type.

## 2. Configure the portfolio

Add the event URL to the ignored `.env.local` file in the portfolio root:

```dotenv
CALENDLY_EVENT_URL=https://calendly.com/your-account/portfolio-consultation
```

Replace the example with the exact event URL copied from Calendly. Do not commit `.env.local`, credentials, OAuth tokens, or private calendar details. The repository's ignore rules exclude local environment files, and the site's Apache rules deny direct requests for dotfiles.

The application only embeds HTTPS URLs hosted on `calendly.com` or `www.calendly.com`. If the setting is missing or invalid, `/book` shows a clear contact fallback instead of a broken or misleading booking widget.

## 3. Verify before announcing bookings

- Open `https://kennedycheroben.co.ke/book` and confirm the live Calendly calendar loads.
- Confirm that the event type displays a 45-minute duration and Africa/Nairobi timezone.
- Check that unavailable periods in the connected Google Calendar are not offered as bookable slots.
- Make a test booking with an address you control, then verify the confirmation and Google Calendar event.
- Test cancellation or rescheduling and confirm that the Google Calendar event updates.
- Confirm that the portfolio page does not expose private calendar event titles or details.

## Architecture and privacy

The PHP portfolio does not store Google OAuth credentials, read private Google Calendar events, or maintain a second appointment database. The browser loads the selected Calendly event type in an iframe. Calendly checks the connected calendars and manages booking lifecycle operations. The portfolio receives only the public event URL through server configuration.

This keeps the website integration small and avoids duplicating scheduling logic or exposing calendar credentials. The public page displays available slots only; personal event details stay within the connected calendar provider.
