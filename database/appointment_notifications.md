# Appointment status notifications

Appointment confirmation and completion SMS are added to the existing `notification_queue`. The clinic admin and assigned dentist workflows enqueue the notice in the same database transaction as the status change. Confirmation texts include the patient's name, appointment date/time, and arrival note; completion texts thank the patient. The clinic admin can also queue an exact custom SMS from the patient details page. The appointment/message request does not call the SMS provider directly.

The CLI worker sends due queue entries:

```powershell
C:\xampp\php\php.exe C:\path\to\SystemMinglaDent_NEW\clinic_portal\send_notifications.php
```

Configure `TEXTBEE_API_KEY` in the environment available to PHP CLI. TextBee is used when that key is set; otherwise, the existing Twilio configuration (`TWILIO_ACCOUNT_SID`, `TWILIO_AUTH_TOKEN`, and `TWILIO_FROM_NUMBER`) remains supported. Philippine mobile numbers entered as `09...` are converted to `+639...` when sent to the provider. Keep API credentials out of source control.

For automatic delivery, run the command periodically with Windows Task Scheduler (for example, once per minute). Ensure the scheduled task has the database and provider environment variables. If email or SMS credentials are not configured, those entries remain pending and the worker reports them as skipped; delivery failures after a provider call are recorded in `notification_queue.last_error`.

On an existing database, back up first and run `php database/migration_update_schema.php` from the project directory to add the `completion` and `custom` notification types. New installations get these types from `database/patient_platform.sql`.

The integration test validates the queued SMS recipient, content, and duplicate protection without contacting TextBee or sending messages to real patients.
