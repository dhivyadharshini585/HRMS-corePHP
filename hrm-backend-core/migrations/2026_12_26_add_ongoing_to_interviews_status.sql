ALTER TABLE interviews
MODIFY COLUMN status ENUM('Scheduled', 'Ongoing', 'Completed', 'Cancelled', 'Rescheduled') NOT NULL DEFAULT 'Scheduled';
