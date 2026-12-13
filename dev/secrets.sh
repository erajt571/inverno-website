#!/bin/sh
set -eu
scanner=zricethezav/gitleaks:v8.30.1@sha256:c00b6bd0aeb3071cbcb79009cb16a60dd9e0a7c60e2be9ab65d25e6bc8abbb7f
# Only Git objects are required, never expose local-only material.
docker run --rm -v "$(pwd)/.git:/repo/.git:ro" -w /repo -e GIT_CONFIG_COUNT=1 \
  -e GIT_CONFIG_KEY_0=safe.directory -e GIT_CONFIG_VALUE_0=/repo "$scanner" \
  git --redact --no-banner --log-opts="${BASE:-origin/main}..HEAD" .
# A synthetic, invalid example exists only on stdin. Distinguish detection from scanner errors.
result=0
printf '%s%s\n' ghp_ AbCdEfGh1234AbCdEfGh1234AbCdEfGh1234 | \
  docker run --rm -i "$scanner" stdin --redact --no-banner --exit-code 42 || result=$?
test "$result" -eq 42
echo "Synthetic credential correctly rejected (42)."
