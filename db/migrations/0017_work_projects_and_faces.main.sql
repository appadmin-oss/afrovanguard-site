-- Projects members run, with evidence, reports and the people involved; face recognition in group photos, opt-in (lib/WorkProjects.php, lib/FaceMatch.php, ADR 0028). Never edit: fix forward.

CREATE TABLE IF NOT EXISTS work_projects (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    title VARCHAR(120) NOT NULL DEFAULT '',
    summary TEXT NOT NULL DEFAULT '',
    parent_id INTEGER NOT NULL DEFAULT 0,
    status VARCHAR(12) NOT NULL DEFAULT 'active',
    starts_on VARCHAR(10) NOT NULL DEFAULT '',
    ends_on VARCHAR(10) NOT NULL DEFAULT '',
    location VARCHAR(120) NOT NULL DEFAULT '',
    created_by INTEGER NOT NULL DEFAULT 0,
    created_at VARCHAR(32) NOT NULL DEFAULT '',
    updated_at VARCHAR(32) NOT NULL DEFAULT ''
);
CREATE INDEX IF NOT EXISTS idx_work_projects_status ON work_projects(status);
CREATE TABLE IF NOT EXISTS work_project_people (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    project_id INTEGER NOT NULL,
    user_id INTEGER NOT NULL,
    role VARCHAR(12) NOT NULL DEFAULT 'member',
    source VARCHAR(12) NOT NULL DEFAULT 'manual',
    tagged_by INTEGER NOT NULL DEFAULT 0,
    created_at VARCHAR(32) NOT NULL DEFAULT ''
);
CREATE UNIQUE INDEX IF NOT EXISTS uq_work_project_people ON work_project_people(project_id, user_id);
CREATE INDEX IF NOT EXISTS idx_work_project_people_user ON work_project_people(user_id);
CREATE TABLE IF NOT EXISTS work_project_evidence (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    project_id INTEGER NOT NULL,
    kind VARCHAR(10) NOT NULL DEFAULT 'photo',
    url VARCHAR(500) NOT NULL DEFAULT '',
    caption VARCHAR(300) NOT NULL DEFAULT '',
    uploaded_by INTEGER NOT NULL DEFAULT 0,
    analysed_at VARCHAR(32) NOT NULL DEFAULT '',
    created_at VARCHAR(32) NOT NULL DEFAULT ''
);
CREATE INDEX IF NOT EXISTS idx_work_project_evidence_project ON work_project_evidence(project_id);
CREATE TABLE IF NOT EXISTS work_project_reports (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    project_id INTEGER NOT NULL,
    title VARCHAR(120) NOT NULL DEFAULT '',
    body TEXT NOT NULL DEFAULT '',
    period_on VARCHAR(10) NOT NULL DEFAULT '',
    status VARCHAR(12) NOT NULL DEFAULT 'draft',
    author_id INTEGER NOT NULL DEFAULT 0,
    published_by INTEGER NOT NULL DEFAULT 0,
    created_at VARCHAR(32) NOT NULL DEFAULT '',
    updated_at VARCHAR(32) NOT NULL DEFAULT ''
);
CREATE INDEX IF NOT EXISTS idx_work_project_reports_project ON work_project_reports(project_id);
CREATE TABLE IF NOT EXISTS work_photo_faces (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    evidence_id INTEGER NOT NULL,
    box VARCHAR(120) NOT NULL DEFAULT '',
    person_id INTEGER NOT NULL DEFAULT 0,
    distance VARCHAR(12) NOT NULL DEFAULT '',
    status VARCHAR(12) NOT NULL DEFAULT 'unknown',
    refused_ids VARCHAR(300) NOT NULL DEFAULT '',
    decided_by INTEGER NOT NULL DEFAULT 0,
    created_at VARCHAR(32) NOT NULL DEFAULT ''
);
CREATE INDEX IF NOT EXISTS idx_work_photo_faces_evidence ON work_photo_faces(evidence_id);
CREATE INDEX IF NOT EXISTS idx_work_photo_faces_person ON work_photo_faces(person_id);
CREATE TABLE IF NOT EXISTS face_enrolments (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL,
    descriptor TEXT NOT NULL DEFAULT '',
    model VARCHAR(40) NOT NULL DEFAULT '',
    consent_text VARCHAR(600) NOT NULL DEFAULT '',
    consented_at VARCHAR(32) NOT NULL DEFAULT ''
);
CREATE INDEX IF NOT EXISTS idx_face_enrolments_user ON face_enrolments(user_id);
