FROM golang:1.21-alpine

WORKDIR /app

RUN apk add --no-cache gcc musl-dev

COPY worker-go/go.mod worker-go/go.sum* ./
RUN go mod download

COPY worker-go/ ./
# Test fixtures live at repo root (resources/strength/*.json), one level
# above worker-go/ -- copied to /resources so `go test` inside this image
# resolves the same relative path (../../resources/strength) it does on
# the host, where worker-go/engine sits two levels under the repo root.
COPY resources/ /resources/

RUN go build -o worker .
RUN go build -o batch-sim ./cmd/batch-sim

CMD ["./worker"]
