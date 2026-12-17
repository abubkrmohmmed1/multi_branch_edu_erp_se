# Guardian attendance notifications

Recording attendance does not send a guardian notification. The attendance API sets `parent_notified` to `false` on new or updated records and tells staff when an absence or late arrival was saved without sending a notice. This does not revise untouched historical records; older `true` flags are not proof of delivery.

Before adding automated delivery:

- Confirm the notification channel with schools and how guardian contact details and permissions will be verified.
- Track pending, sent, failed, and, where the provider confirms it, delivered separately. Do not equate a queued message with a sent one.
- Prevent duplicates when attendance is edited, the API retries, or a delivery job restarts. Test the behavior with synthetic guardian data before enabling delivery.
