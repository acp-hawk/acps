#!/usr/bin/env python3
"""
Google Auth helper for ACPS90

Provides:
 - Service account credentials (optionally delegated to a user)
 - OAuth2 web flow for user credentials (saved to JSON token file)

Environment variables used:
 - GOOGLE_APPLICATION_CREDENTIALS: Path to service account JSON key
 - OAUTH_TOKEN_STORE_PATH: Path to store user OAuth token JSON
 - REDIRECT_URI: Redirect URI for OAuth web flow (default: http://localhost)

Install:
 pip install google-auth google-auth-oauthlib google-api-python-client

Usage examples:
  # Run OAuth web flow and save token
  python scripts/google_auth.py --oauth --scopes gmail.send,drive.file --client-secrets config/google/credentials.json --token-store config/google/token.json

  # Build service account credentials (optionally impersonate a user)
  from scripts.google_auth import get_service_account_credentials
  creds = get_service_account_credentials(['https://www.googleapis.com/auth/drive.file'], subject='user@domain')

"""
import os
import json
import argparse
from typing import List, Optional

from google.auth.transport.requests import Request
from google.oauth2 import service_account
from google.oauth2.credentials import Credentials
from google_auth_oauthlib.flow import InstalledAppFlow
from googleapiclient.discovery import build


DEFAULT_REDIRECT_URI = os.environ.get('REDIRECT_URI', 'http://localhost')


def get_service_account_credentials(scopes: List[str], subject: Optional[str] = None):
    """Load service account credentials from GOOGLE_APPLICATION_CREDENTIALS and optionally impersonate `subject`.

    Args:
        scopes: list of OAuth scopes
        subject: optional user to impersonate (domain-wide delegation)
    Returns:
        google.auth.credentials.Credentials
    """
    key_path = os.environ.get('GOOGLE_APPLICATION_CREDENTIALS')
    if not key_path or not os.path.exists(key_path):
        raise FileNotFoundError('GOOGLE_APPLICATION_CREDENTIALS not set or file does not exist')

    if subject:
        creds = service_account.Credentials.from_service_account_file(key_path, scopes=scopes, subject=subject)
    else:
        creds = service_account.Credentials.from_service_account_file(key_path, scopes=scopes)

    return creds


def run_oauth_flow(scopes: List[str], client_secrets_file: str, token_store: str):
    """Run OAuth2 installed app flow and save credentials to token_store (JSON).

    Uses google-auth-oauthlib InstalledAppFlow which opens a local server for the redirect.
    """
    if not os.path.exists(client_secrets_file):
        raise FileNotFoundError(f'client_secrets_file not found: {client_secrets_file}')

    flow = InstalledAppFlow.from_client_secrets_file(client_secrets_file, scopes=scopes, redirect_uri=DEFAULT_REDIRECT_URI)
    creds = flow.run_local_server(port=0)

    save_credentials_to_file(creds, token_store)
    return creds


def save_credentials_to_file(creds: Credentials, path: str):
    os.makedirs(os.path.dirname(path), exist_ok=True)
    # Credentials.to_json() available in google-auth
    try:
        data = creds.to_json()
        with open(path, 'w') as f:
            f.write(data)
    except Exception:
        # Fallback: serialize fields
        token_data = {
            'token': creds.token,
            'refresh_token': getattr(creds, 'refresh_token', None),
            'token_uri': creds.token_uri,
            'client_id': creds.client_id,
            'client_secret': creds.client_secret,
            'scopes': list(creds.scopes) if creds.scopes else None,
            'expiry': creds.expiry.isoformat() if creds.expiry else None,
        }
        with open(path, 'w') as f:
            json.dump(token_data, f, indent=2)


def load_credentials_from_file(path: str) -> Optional[Credentials]:
    if not os.path.exists(path):
        return None
    with open(path, 'r') as f:
        data = json.load(f)

    # If file contains full google-auth credentials JSON produced by to_json(), use from_authorized_user_file
    try:
        creds = Credentials.from_authorized_user_file(path)
        return creds
    except Exception:
        # Try manual reconstruction
        if 'token' in data:
            creds = Credentials(
                token=data.get('token'),
                refresh_token=data.get('refresh_token'),
                token_uri=data.get('token_uri'),
                client_id=data.get('client_id'),
                client_secret=data.get('client_secret'),
                scopes=data.get('scopes')
            )
            return creds
    return None


def build_service(api_name: str, api_version: str, creds):
    return build(api_name, api_version, credentials=creds)


def _parse_scopes(s: str) -> List[str]:
    parts = [p.strip() for p in s.split(',') if p.strip()]
    return parts


def main():
    parser = argparse.ArgumentParser(description='Google Auth helper for ACPS90')
    parser.add_argument('--oauth', action='store_true', help='Run OAuth web flow and save token')
    parser.add_argument('--service-account', action='store_true', help='Show service account credential info')
    parser.add_argument('--scopes', type=str, default='https://www.googleapis.com/auth/gmail.send,https://www.googleapis.com/auth/drive.file')
    parser.add_argument('--client-secrets', type=str, default='config/google/credentials.json')
    parser.add_argument('--token-store', type=str, default=os.environ.get('OAUTH_TOKEN_STORE_PATH', 'config/google/token.json'))
    parser.add_argument('--subject', type=str, help='User to impersonate when using service account (domain-wide delegation)')
    args = parser.parse_args()

    scopes = _parse_scopes(args.scopes)

    if args.oauth:
        creds = run_oauth_flow(scopes, args.client_secrets, args.token_store)
        print('OAuth credentials saved to', args.token_store)
        return

    if args.service_account:
        creds = get_service_account_credentials(scopes, subject=args.subject)
        print('Service account credentials loaded. Scopes:', creds.scopes)
        if args.subject:
            print('Impersonating subject:', args.subject)
        return

    parser.print_help()


if __name__ == '__main__':
    main()
