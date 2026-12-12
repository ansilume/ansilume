# The Playwright image of the release that tests/e2e/package.json pins, with
# its browsers: npm ci installs exactly what package-lock.json locks, and the
# browsers of the image are those of that release, so nothing is downloaded
# while the image builds (DevelopmentImagesTest keeps the three on one
# version: Dependabot proposes a new image, whose pull request needs the
# package and the lock of the same release).
FROM mcr.microsoft.com/playwright:v1.66.0-noble@sha256:34fd38488e4367bb217f88795119f8f07eb2822ee8684d7f24d3430945319bbe

WORKDIR /e2e

COPY tests/e2e/package.json tests/e2e/package-lock.json ./
RUN npm ci --ignore-scripts --no-audit --no-fund

COPY tests/e2e/ ./

CMD ["npx", "playwright", "test"]
