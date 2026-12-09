# The Playwright image of the release that tests/e2e/package.json pins, with
# its browsers: npm ci installs exactly what package-lock.json locks, and the
# browsers of the image are those of that release, so nothing is downloaded
# while the image builds (DevelopmentImagesTest keeps the three on one
# version: Dependabot proposes a new image, whose pull request needs the
# package and the lock of the same release).
FROM mcr.microsoft.com/playwright:v1.65.2-noble@sha256:d25b33f3d4d72b7cdc149823ebe8ced8df5d9cd2ceb543cfc92e1bfac071d2e5

WORKDIR /e2e

COPY tests/e2e/package.json tests/e2e/package-lock.json ./
RUN npm ci --ignore-scripts --no-audit --no-fund

COPY tests/e2e/ ./

CMD ["npx", "playwright", "test"]
