-- Threads: token berlaku 60 hari, perlu tahu kapan habis untuk diperpanjang cron. Jalankan SEKALI di database yang sudah berjalan.
ALTER TABLE social_accounts ADD COLUMN expires_at INT NULL;
