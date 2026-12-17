# SPDX-License-Identifier: AGPL-3.0-or-later
# The Joplin terminal app, used to create the test notes and to check JoplinNC's changes.
FROM node:22-bookworm-slim
RUN apt-get update && apt-get install -y --no-install-recommends curl ca-certificates python3 build-essential \
	&& rm -rf /var/lib/apt/lists/*
RUN npm install -g joplin@3.7.1 && joplin version
ENV LANG=C.UTF-8
