# Uploading CRM (Version 1.0), PHP edition, to GitHub

1. Create a private repository (for example `mktopshub/edm-build`).
2. In the project folder (the one containing `public/`), run:

```bash
git init
git add .
git status            # check: no data/, jobs/, or bin/node_modules/ in the list
git commit -m "CRM (Version 1.0), PHP edition"
git branch -M main
git remote add origin https://github.com/mktopshub/edm-build.git
git push -u origin main
```

Sign in with a personal access token (repo scope) when Git asks for a password.

3. Check the **Actions** tab: the CI run lints every PHP file, runs `tests/unit.php`, and checks the Node helper.
4. Keys (`IMGUR_CLIENT_ID`, `ANTHROPIC_API_KEY`) are set on the server, never in the repository.
5. Deployment is covered in the README ("Run in Docker" and "Run on Apache").
