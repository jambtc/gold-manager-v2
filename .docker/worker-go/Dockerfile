FROM golang:1.21-alpine

WORKDIR /app

RUN apk add --no-cache gcc musl-dev

COPY worker-go/go.mod worker-go/go.sum* ./
RUN go mod download

COPY worker-go/ ./

RUN go build -o worker .
RUN go build -o batch-sim ./cmd/batch-sim

CMD ["./worker"]
