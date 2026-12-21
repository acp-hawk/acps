"""Google auth configuration helpers for ACPS90.

This module exposes constants and helper functions to read project identifiers
and scopes from environment variables or from the JSON files placed under
`config/google/` (service account and client secrets).

It intentionally avoids hardcoding secrets; prefer setting environment
variables:
 - GCP_PROJECT_ID
 - OAUTH_CLIENT_ID
 - OAUTH_CLIENT_SECRET
 - SERVICE_ACCOUNT_EMAIL
 - WORKSPACE_DELEGATED_USER (optional)

If those are not present, the module will try to read them from the
service account JSON and the installed client_secret JSON that are already
present in the repo (for convenience in local dev only).
"""
from __future__ import annotations
import os
import json
from typing import List, Optional


def _read_json(path: str) -> Optional[dict]:
    try:
        with open(path, 'r', encoding='utf-8') as f:
            return json.load(f)
    except Exception:
        return None


# Primary identifiers (environment variables preferred)
GCP_PROJECT_ID = os.environ.get('GCP_PROJECT_ID')
OAUTH_CLIENT_ID = os.environ.get('OAUTH_CLIENT_ID')
OAUTH_CLIENT_SECRET = os.environ.get('OAUTH_CLIENT_SECRET')
SERVICE_ACCOUNT_EMAIL = os.environ.get('SERVICE_ACCOUNT_EMAIL')
WORKSPACE_DELEGATED_USER = os.environ.get('WORKSPACE_DELEGATED_USER')

# Try to populate from repo JSONs if env vars missing (convenience only)
if not SERVICE_ACCOUNT_EMAIL:
    sa_path = os.path.join(os.path.dirname(__file__), '..', 'config', 'google', 'acps-hawksnest-0835971dea5b.json')
    sa_path = os.path.normpath(sa_path)
    sa = _read_json(sa_path)
    if sa and sa.get('client_email'):
        SERVICE_ACCOUNT_EMAIL = sa.get('client_email')
    if not GCP_PROJECT_ID and sa and sa.get('project_id'):
        GCP_PROJECT_ID = sa.get('project_id')

if not OAUTH_CLIENT_ID or not OAUTH_CLIENT_SECRET:
    client_secret_path = os.path.join(os.path.dirname(__file__), '..', 'config', 'google', 'client_secret_84874139595-1p95fg0qag4gb7u91raqomo3vmb1sa0t.apps.googleusercontent.com.json')
    client_secret_path = os.path.normpath(client_secret_path)
    cs = _read_json(client_secret_path)
    if cs:
        installed = cs.get('installed') or cs.get('web')
        if installed:
            if not OAUTH_CLIENT_ID:
                OAUTH_CLIENT_ID = installed.get('client_id')
            if not OAUTH_CLIENT_SECRET:
                OAUTH_CLIENT_SECRET = installed.get('client_secret')


# Scopes (use most restrictive scopes necessary)
GMAIL_READONLY_SCOPE = 'https://www.googleapis.com/auth/gmail.readonly'
GMAIL_SEND_SCOPE = 'https://www.googleapis.com/auth/gmail.send'
DRIVE_FILE_SCOPE = 'https://www.googleapis.com/auth/drive.file'
DRIVE_READONLY_SCOPE = 'https://www.googleapis.com/auth/drive.readonly'

DEFAULT_OAUTH_SCOPES: List[str] = [GMAIL_SEND_SCOPE, DRIVE_FILE_SCOPE]


# Sample high-level prompt (for agent/documentation)
SAMPLE_AGENT_PROMPT = (
    "Update our Python implementation to use the google-auth and google-api-python-client "
    "libraries. Replace oauth2client methods. Ensure the script handles OAuth 2.0 Web Flow "
    "for user-based actions and Service Account impersonation for automated tasks. Use the "
    "identifiers: GCP_PROJECT_ID, OAUTH_CLIENT_ID, and SERVICE_ACCOUNT_EMAIL. All secrets must "
    "be loaded from environment variables. Configure the scopes for gmail.send and drive.file."
)


def as_dict() -> dict:
    return {
        'GCP_PROJECT_ID': GCP_PROJECT_ID,
        'OAUTH_CLIENT_ID': OAUTH_CLIENT_ID,
        'OAUTH_CLIENT_SECRET': bool(bool(OAUTH_CLIENT_SECRET)),
        'SERVICE_ACCOUNT_EMAIL': SERVICE_ACCOUNT_EMAIL,
        'WORKSPACE_DELEGATED_USER': WORKSPACE_DELEGATED_USER,
        'DEFAULT_OAUTH_SCOPES': DEFAULT_OAUTH_SCOPES,
    }


if __name__ == '__main__':
    # Print non-secret summary for quick verification
    info = as_dict()
    info['OAUTH_CLIENT_SECRET'] = 'SET' if OAUTH_CLIENT_SECRET else 'MISSING'
    print(json.dumps(info, indent=2))
