#!/bin/sh
# Fetches enron.pst (14 MB, from pst-extractor's tests, MIT; public Enron e-mail) for the archive tests.
# CI runs this; it is not kept in the repository.
set -eu
here=$(dirname "$0")/fixtures
url=https://raw.githubusercontent.com/epfromer/pst-extractor/7d08ef9bc7112c23275fa948306c76bba6e24fba/src/__tests__/testdata/enron.pst
sum=6152489de3472be6f1f840935d34b6dbf5f62b025dd015929ea9cf66eb5a5b46
[ -f "$here/enron.pst" ] || curl -fsSL -o "$here/enron.pst" "$url"
echo "$sum  $here/enron.pst" | sha256sum -c -
