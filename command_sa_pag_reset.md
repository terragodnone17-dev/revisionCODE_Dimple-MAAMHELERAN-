$stamp = Get-Date -Format 'yyyyMMdd-HHmmss'
Move-Item -LiteralPath '.\database\database.sqlite' -Destination ".\database\database-before-reset-$stamp.sqlite"
php artisan station:setup