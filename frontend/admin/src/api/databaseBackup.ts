import { http } from "@/utils/http";

export interface BackupItem {
  id: string;
  prefix: string;
  filename: string;
  path: string;
  size: number;
  created_at: string;
  has_schema: boolean;
  schema_size: number;
}

export interface BackupSettings {
  keep_days: number;
  min_keep: number;
  cos_keep_days: number;
  cos_min_keep: number;
  cos_keep_local: boolean;
  cos_enabled: boolean;
  cos_region: string;
  cos_bucket: string;
  cos_prefix: string;
  cos_configured: boolean;
}

export type BackupSettingsUpdate = Omit<BackupSettings, "cos_configured"> & {
  cos_secret_id: string;
  cos_secret_key: string;
};

export function getBackupSettings(): Promise<BaseResponse<BackupSettings>> {
  return http.request<BaseResponse<BackupSettings>>(
    "get",
    "/database/backup-settings"
  );
}

export function updateBackupSettings(
  data: BackupSettingsUpdate
): Promise<BaseResponse> {
  return http.request<BaseResponse>("patch", "/database/backup-settings", {
    data
  });
}

export function testBackupConnection(
  data: Pick<
    BackupSettingsUpdate,
    | "cos_bucket"
    | "cos_region"
    | "cos_prefix"
    | "cos_keep_days"
    | "cos_secret_id"
    | "cos_secret_key"
  >
): Promise<BaseResponse> {
  return http.request<BaseResponse>(
    "post",
    "/database/backup-settings/test-connection",
    { data },
    { timeout: 20000, suppressErrorMessage: true }
  );
}

export interface JobProgress {
  status: "queued" | "running" | "completed" | "failed";
  stage?: string;
  message: string;
  backup_id?: string;
  progress?: number;
  percent?: number;
  updated_at?: string;
}

export interface RestoreSchemaDiff {
  has_difference: boolean;
  missing_tables: string[];
  extra_tables: string[];
  changed_tables: string[];
}

export interface RestorePreflightMessage {
  code: string;
  message: string;
  facts?: Record<string, unknown>;
}

export interface MysqlVersionFacts {
  vendor: string;
  version: string;
  series: string;
}

export interface RestorePreflightResult {
  runnable: boolean;
  hard_blockers: RestorePreflightMessage[];
  confirmations: RestorePreflightMessage[];
  warnings: RestorePreflightMessage[];
  artifact: {
    id: string | null;
    legacy: boolean | null;
    sql: string | null;
    schema: string | null;
    integrity: {
      verified: boolean;
      compressed_bytes?: number;
      uncompressed_bytes?: number;
      gzip_eof?: boolean;
    };
  };
  toolchain: {
    supported: boolean;
    errors: string[];
    warnings: string[];
    server?: MysqlVersionFacts;
    mysql?: MysqlVersionFacts | null;
    gzip?: { version: string };
  };
  versions: {
    backup_application: Record<string, string | null> | null;
    current_application: Record<string, string | null>;
    backup_toolchain: Record<string, string | null> | null;
    current_server: MysqlVersionFacts | null;
    current_mysql_client: MysqlVersionFacts | null;
  };
  schema: {
    authoritative: boolean;
    diff: RestoreSchemaDiff;
  };
  space: {
    backup_data_and_indexes_bytes: number;
    current_tables_retained_bytes: number;
    streaming_temp_bytes: number;
    total_estimated_footprint_bytes: number;
    available_bytes: number | null;
    verified: boolean;
    note: string;
  };
  state: { state: string };
}

export function listBackups(): Promise<
  BaseResponse<{ items: BackupItem[]; total: number }>
> {
  return http.request<BaseResponse<{ items: BackupItem[]; total: number }>>(
    "get",
    "/database/backups"
  );
}

export function listCosBackups(): Promise<
  BaseResponse<{ items: BackupItem[]; total: number }>
> {
  return http.request<BaseResponse<{ items: BackupItem[]; total: number }>>(
    "get",
    "/database/backups/cos",
    undefined,
    { timeout: 35000, suppressErrorMessage: true }
  );
}

export function prepareCosRestore(
  backup: BackupItem
): Promise<BaseResponse<{ token: string }>> {
  return http.request<BaseResponse<{ token: string }>>(
    "post",
    `/database/backups/cos/${encodeURIComponent(backup.id)}/prepare-restore`,
    { data: { path: backup.path } }
  );
}

export function issueCosDownloadToken(
  backup: BackupItem
): Promise<BaseResponse<{ url: string } | { preparation_token: string }>> {
  return http.request(
    "post",
    `/database/backups/cos/${encodeURIComponent(backup.id)}/download-token`,
    { data: { path: backup.path }, timeout: 20000 }
  );
}

export function deleteCosBackup(backup: BackupItem): Promise<BaseResponse> {
  return http.request<BaseResponse>(
    "delete",
    `/database/backups/cos/${encodeURIComponent(backup.id)}`,
    { data: { path: backup.path } },
    { timeout: 20000 }
  );
}

export function createBackup(): Promise<BaseResponse<{ token: string }>> {
  return http.request<BaseResponse<{ token: string }>>(
    "post",
    "/database/backups"
  );
}

export function getJobStatus(
  token: string
): Promise<BaseResponse<{ progress: JobProgress }>> {
  return http.request<BaseResponse<{ progress: JobProgress }>>(
    "get",
    `/database/jobs/${token}`
  );
}

export function getRestorePreflight(
  backupId: string
): Promise<BaseResponse<RestorePreflightResult>> {
  return http.request<BaseResponse<RestorePreflightResult>>(
    "get",
    `/database/backups/${backupId}/restore-preflight`,
    undefined,
    { timeout: 300000, suppressErrorMessage: true }
  );
}

export function restoreBackup(
  backupId: string,
  allowSchemaDifference: boolean
): Promise<BaseResponse<{ token: string }>> {
  return http.request<BaseResponse<{ token: string }>>(
    "post",
    `/database/backups/${backupId}/restore`,
    { data: { allow_schema_difference: allowSchemaDifference } }
  );
}

export function deleteBackup(
  backupId: string
): Promise<BaseResponse<{ deleted: number }>> {
  return http.request<BaseResponse<{ deleted: number }>>(
    "delete",
    `/database/backups/${backupId}`
  );
}

export function issueDownloadToken(
  backupId: string
): Promise<BaseResponse<{ token: string; expires_in: number; url: string }>> {
  return http.request<
    BaseResponse<{ token: string; expires_in: number; url: string }>
  >("post", `/database/backups/${backupId}/download-token`);
}
