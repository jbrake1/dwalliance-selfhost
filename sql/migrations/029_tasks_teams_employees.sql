-- 029_tasks_teams_employees.sql  (refs #100)  ADDITIVE ONLY. No data changes.
-- Staging first (dw_staging on dw-staging-db, app-host). Production (dwalliance on the app-host primary) only after the operator's yes.
-- Never apply to app-host or app-host (127.0.0.1). 027 = affiliate payouts, 028 = affiliate click reporting, so this is 029.
--
-- /employees     employees          people of the brand who work for it (only employees can be team members)
-- /teams         teams              named teams (one may be the brand default, used for auto-assign suggestions)
-- /teams/members team_members       employees in teams
-- /tasks         tasks              to-do items, typed or read from a /files photo (source_file_id, source_line)
-- /tasks/assigned_to task_assigned_to  named people on a task + the team they were picked through (never a whole team)
-- /tasks/tools   task_tools         tools needed
-- /tasks/materials task_materials   materials needed (+ quantity)
-- /tasks/done    task_done          link to the /notes work-log note + comment (like note_files)
-- Every table: id varchar(50), brand, created, created_by, and a _history twin (history_id, action, archived_at)
-- written by DwTasks::archive in the same transaction, with changed_by = the session person who made the change. data_access(+_history).module_name gets TASK, TEAM, EMPLOYEE.

CREATE TABLE employees (
  id           VARCHAR(50)  NOT NULL,
  person_id    VARCHAR(50)  NOT NULL,
  brand        VARCHAR(10)  NOT NULL,
  created      DATETIME     NOT NULL,
  created_by   VARCHAR(50)  NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_employees_person_brand (person_id, brand),
  KEY idx_employees_brand_created (brand, created)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE employees_history (
  history_id   VARCHAR(50)  NOT NULL,
  id           VARCHAR(50)  NOT NULL,
  person_id    VARCHAR(50)  NOT NULL,
  brand        VARCHAR(10)  NOT NULL,
  created      DATETIME     NOT NULL,
  created_by   VARCHAR(50)  NOT NULL,
  action       ENUM('INSERT','UPDATE','DELETE') NOT NULL,
  archived_at  DATETIME     NOT NULL,
  changed_by   VARCHAR(50)  NOT NULL,
  PRIMARY KEY (history_id),
  KEY idx_employees_history_id (id),
  KEY idx_employees_history_brand (brand, archived_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE teams (
  id           VARCHAR(50)  NOT NULL,
  name         VARCHAR(100) NOT NULL,
  description  VARCHAR(255) NULL DEFAULT NULL,
  is_default   TINYINT(1)   NOT NULL DEFAULT 0,
  brand        VARCHAR(10)  NOT NULL,
  created      DATETIME     NOT NULL,
  created_by   VARCHAR(50)  NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_teams_brand_name (brand, name),
  KEY idx_teams_brand_default (brand, is_default)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE teams_history (
  history_id   VARCHAR(50)  NOT NULL,
  id           VARCHAR(50)  NOT NULL,
  name         VARCHAR(100) NOT NULL,
  description  VARCHAR(255) NULL DEFAULT NULL,
  is_default   TINYINT(1)   NOT NULL DEFAULT 0,
  brand        VARCHAR(10)  NOT NULL,
  created      DATETIME     NOT NULL,
  created_by   VARCHAR(50)  NOT NULL,
  action       ENUM('INSERT','UPDATE','DELETE') NOT NULL,
  archived_at  DATETIME     NOT NULL,
  changed_by   VARCHAR(50)  NOT NULL,
  PRIMARY KEY (history_id),
  KEY idx_teams_history_id (id),
  KEY idx_teams_history_brand (brand, archived_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE team_members (
  id               VARCHAR(50)  NOT NULL,
  team_id          VARCHAR(50)  NOT NULL,
  person_id        VARCHAR(50)  NOT NULL,
  role_description VARCHAR(200) NULL DEFAULT NULL,
  brand            VARCHAR(10)  NOT NULL,
  created          DATETIME     NOT NULL,
  created_by       VARCHAR(50)  NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_team_members_team_person (team_id, person_id),
  KEY idx_team_members_person_brand (person_id, brand),
  KEY idx_team_members_brand (brand)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE team_members_history (
  history_id   VARCHAR(50)  NOT NULL,
  id               VARCHAR(50)  NOT NULL,
  team_id          VARCHAR(50)  NOT NULL,
  person_id        VARCHAR(50)  NOT NULL,
  role_description VARCHAR(200) NULL DEFAULT NULL,
  brand            VARCHAR(10)  NOT NULL,
  created          DATETIME     NOT NULL,
  created_by       VARCHAR(50)  NOT NULL,
  action       ENUM('INSERT','UPDATE','DELETE') NOT NULL,
  archived_at  DATETIME     NOT NULL,
  changed_by   VARCHAR(50)  NOT NULL,
  PRIMARY KEY (history_id),
  KEY idx_team_members_history_id (id),
  KEY idx_team_members_history_brand (brand, archived_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE tasks (
  id             VARCHAR(50)  NOT NULL,
  description    TEXT         NOT NULL,
  location       VARCHAR(100) NULL DEFAULT NULL,
  status         ENUM('open','in_progress','done') NOT NULL DEFAULT 'open',
  source_file_id VARCHAR(50)  NULL DEFAULT NULL,
  source_line    VARCHAR(500) NULL DEFAULT NULL,
  source_line_no INT UNSIGNED NULL DEFAULT NULL,
  person_id      VARCHAR(50)  NOT NULL,
  brand          VARCHAR(10)  NOT NULL,
  created        DATETIME     NOT NULL,
  created_by     VARCHAR(50)  NOT NULL,
  PRIMARY KEY (id),
  KEY idx_tasks_brand_status_created (brand, status, created),
  KEY idx_tasks_brand_created (brand, created),
  KEY idx_tasks_source_file (source_file_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE tasks_history (
  history_id   VARCHAR(50)  NOT NULL,
  id             VARCHAR(50)  NOT NULL,
  description    TEXT         NOT NULL,
  location       VARCHAR(100) NULL DEFAULT NULL,
  status         ENUM('open','in_progress','done') NOT NULL DEFAULT 'open',
  source_file_id VARCHAR(50)  NULL DEFAULT NULL,
  source_line    VARCHAR(500) NULL DEFAULT NULL,
  source_line_no INT UNSIGNED NULL DEFAULT NULL,
  person_id      VARCHAR(50)  NOT NULL,
  brand          VARCHAR(10)  NOT NULL,
  created        DATETIME     NOT NULL,
  created_by     VARCHAR(50)  NOT NULL,
  action       ENUM('INSERT','UPDATE','DELETE') NOT NULL,
  archived_at  DATETIME     NOT NULL,
  changed_by   VARCHAR(50)  NOT NULL,
  PRIMARY KEY (history_id),
  KEY idx_tasks_history_id (id),
  KEY idx_tasks_history_brand (brand, archived_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE task_assigned_to (
  id               VARCHAR(50)  NOT NULL,
  task_id          VARCHAR(50)  NOT NULL,
  person_id        VARCHAR(50)  NOT NULL,
  team_id          VARCHAR(50)  NOT NULL,
  role_description VARCHAR(200) NULL DEFAULT NULL,
  brand            VARCHAR(10)  NOT NULL,
  created          DATETIME     NOT NULL,
  created_by       VARCHAR(50)  NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_task_assigned_task_person (task_id, person_id),
  KEY idx_task_assigned_person_brand (person_id, brand),
  KEY idx_task_assigned_team (team_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE task_assigned_to_history (
  history_id   VARCHAR(50)  NOT NULL,
  id               VARCHAR(50)  NOT NULL,
  task_id          VARCHAR(50)  NOT NULL,
  person_id        VARCHAR(50)  NOT NULL,
  team_id          VARCHAR(50)  NOT NULL,
  role_description VARCHAR(200) NULL DEFAULT NULL,
  brand            VARCHAR(10)  NOT NULL,
  created          DATETIME     NOT NULL,
  created_by       VARCHAR(50)  NOT NULL,
  action       ENUM('INSERT','UPDATE','DELETE') NOT NULL,
  archived_at  DATETIME     NOT NULL,
  changed_by   VARCHAR(50)  NOT NULL,
  PRIMARY KEY (history_id),
  KEY idx_task_assigned_to_history_id (id),
  KEY idx_task_assigned_to_history_brand (brand, archived_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE task_tools (
  id           VARCHAR(50)  NOT NULL,
  task_id      VARCHAR(50)  NOT NULL,
  tools        TEXT         NOT NULL,
  person_id    VARCHAR(50)  NOT NULL,
  brand        VARCHAR(10)  NOT NULL,
  created      DATETIME     NOT NULL,
  created_by   VARCHAR(50)  NOT NULL,
  PRIMARY KEY (id),
  KEY idx_task_tools_task_brand (task_id, brand)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE task_tools_history (
  history_id   VARCHAR(50)  NOT NULL,
  id           VARCHAR(50)  NOT NULL,
  task_id      VARCHAR(50)  NOT NULL,
  tools        TEXT         NOT NULL,
  person_id    VARCHAR(50)  NOT NULL,
  brand        VARCHAR(10)  NOT NULL,
  created      DATETIME     NOT NULL,
  created_by   VARCHAR(50)  NOT NULL,
  action       ENUM('INSERT','UPDATE','DELETE') NOT NULL,
  archived_at  DATETIME     NOT NULL,
  changed_by   VARCHAR(50)  NOT NULL,
  PRIMARY KEY (history_id),
  KEY idx_task_tools_history_id (id),
  KEY idx_task_tools_history_brand (brand, archived_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE task_materials (
  id           VARCHAR(50)  NOT NULL,
  task_id      VARCHAR(50)  NOT NULL,
  materials    TEXT         NOT NULL,
  quantity     VARCHAR(50)  NULL DEFAULT NULL,
  person_id    VARCHAR(50)  NOT NULL,
  brand        VARCHAR(10)  NOT NULL,
  created      DATETIME     NOT NULL,
  created_by   VARCHAR(50)  NOT NULL,
  PRIMARY KEY (id),
  KEY idx_task_materials_task_brand (task_id, brand)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE task_materials_history (
  history_id   VARCHAR(50)  NOT NULL,
  id           VARCHAR(50)  NOT NULL,
  task_id      VARCHAR(50)  NOT NULL,
  materials    TEXT         NOT NULL,
  quantity     VARCHAR(50)  NULL DEFAULT NULL,
  person_id    VARCHAR(50)  NOT NULL,
  brand        VARCHAR(10)  NOT NULL,
  created      DATETIME     NOT NULL,
  created_by   VARCHAR(50)  NOT NULL,
  action       ENUM('INSERT','UPDATE','DELETE') NOT NULL,
  archived_at  DATETIME     NOT NULL,
  changed_by   VARCHAR(50)  NOT NULL,
  PRIMARY KEY (history_id),
  KEY idx_task_materials_history_id (id),
  KEY idx_task_materials_history_brand (brand, archived_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE task_done (
  id           VARCHAR(50)  NOT NULL,
  task_id      VARCHAR(50)  NOT NULL,
  note_id      VARCHAR(50)  NOT NULL,
  comment      TEXT         NULL,
  person_id    VARCHAR(50)  NOT NULL,
  brand        VARCHAR(10)  NOT NULL,
  created      DATETIME     NOT NULL,
  created_by   VARCHAR(50)  NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_task_done_task_note (task_id, note_id),
  KEY idx_task_done_note (note_id),
  KEY idx_task_done_brand (brand)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE task_done_history (
  history_id   VARCHAR(50)  NOT NULL,
  id           VARCHAR(50)  NOT NULL,
  task_id      VARCHAR(50)  NOT NULL,
  note_id      VARCHAR(50)  NOT NULL,
  comment      TEXT         NULL,
  person_id    VARCHAR(50)  NOT NULL,
  brand        VARCHAR(10)  NOT NULL,
  created      DATETIME     NOT NULL,
  created_by   VARCHAR(50)  NOT NULL,
  action       ENUM('INSERT','UPDATE','DELETE') NOT NULL,
  archived_at  DATETIME     NOT NULL,
  changed_by   VARCHAR(50)  NOT NULL,
  PRIMARY KEY (history_id),
  KEY idx_task_done_history_id (id),
  KEY idx_task_done_history_brand (brand, archived_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

ALTER TABLE data_access
  MODIFY module_name ENUM(
    'LOGIN','FILE','STORE','EVENT','DONATION','SURVEY','CRM','NOTE','DNS','DOMAIN','AFFILIATE','TASK','TEAM','EMPLOYEE'
  ) NOT NULL;

ALTER TABLE data_access_history
  MODIFY module_name ENUM(
    'LOGIN','FILE','STORE','EVENT','DONATION','SURVEY','CRM','NOTE','DNS','DOMAIN','AFFILIATE','TASK','TEAM','EMPLOYEE'
  ) NOT NULL;
