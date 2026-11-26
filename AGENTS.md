# sme-inventory

- Read [README.md](README.md) for the PHP 8.5 Docker commands and the dedicated MySQL test database.
- Keep order and inventory writes in the corresponding workflow in `app/Services`. Route Filament actions through these operations.
- Run the MySQL suite after changing posting, reversal, or order fulfillment. The SQLite suite covers the same feature interfaces without row-lock contention.
- See [Laravel Boost guidelines](CLAUDE.md) for the installed package conventions.
