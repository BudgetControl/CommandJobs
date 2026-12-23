# BudgetControl Ms template

This repository contains the code of microservice budgetcontrol jobs client application.

## Prerequisites

- Docker: [Install Docker](https://docs.docker.com/get-docker/)
- Task: [Install Task](https://taskfile.dev/#/installation)

## Getting Started

1. Clone this repository:

    ```bash
    git clone https://github.com/BudgetControl/CommandJobs.git
    ```

2. Build and run the Docker containers:

    ```bash
    task build:dev
    ```

## Task Commands

- `task build:dev`: Install and build dev application.
- `task run:db`: Build and run dev database

### Test with mailhog service
You can use an fake mailhog server
- docker run --rm -d --name mailhog -p 8025:8025 -p 1025:1025 mailhog/mailhog
- docker network connect [network_name] mailhog

## Contributing

Contributions are welcome! Please read our [Contribution Guidelines](CONTRIBUTING.md) for more information.

## License

This project is licensed under the [MIT License](LICENSE).
# Scheduled bank synchronization

Set `SYNC_API_BASE_URL` to the internal Sync service URL, `API_SECRET` to Sync's
`SECRET_KEY`, and `SYNC_JOB_SECRET` to the same independent secret configured
in Sync. Configure each bank account with a manual sync first, then schedule:

```sh
php console bank:sync
```

When a wallet is no longer synchronized (consent expired or closed by the bank),
the command sends one email and one push to the user who linked it, through the
Notifications service (`NOTIFICATION_MS_URL`). Failed messages are retried on
the next run, one channel at a time. This requires the Schema Registry migration
`20261223000000_track_out_of_sync_wallets.php`; without it no message is sent.

The command returns a nonzero exit status if any account or notification fails.
Wallets waiting for the user to reconnect are not counted as failures. Keep the service
endpoint on the private network.

# Payment due reminders

The scheduled `entry:check-bill-reminder` job sends a push to each workspace
member for planned expenses and debits due on the following calendar day.
It runs daily at 08:00 UTC in the Serverless configuration. Calendar dates use
the PHP runtime timezone; configure that timezone consistently with the stored
entry dates. The recurring-entry generation job must also be running, as it
creates the planned transactions consumed by the reminder.

Use a persistent cache shared by job invocations (for example Redis or DynamoDB)
for notification deduplication, and configure `NOTIFICATION_MS_URL` and
`API_SECRET` for the Notifications service. Users need registered push tokens.
The `--days` option selects a different future calendar day when running manually.
