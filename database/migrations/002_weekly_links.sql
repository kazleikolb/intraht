-- Wochen-Weeklies eindeutig machen und Aufgaben mit ihrem Weekly verknüpfen.
ALTER TABLE weeklies
  ADD COLUMN week_start DATE DEFAULT NULL,
  ADD UNIQUE KEY uq_weekly_week (week_start);

ALTER TABLE tasks
  ADD COLUMN source ENUM('manual','weekly') NOT NULL DEFAULT 'manual' AFTER priority,
  ADD COLUMN weekly_id INT DEFAULT NULL,
  ADD CONSTRAINT fk_tasks_weekly FOREIGN KEY (weekly_id) REFERENCES weeklies(id) ON DELETE SET NULL;
