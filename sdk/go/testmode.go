package suawave

import (
	"context"
	"fmt"
	"net/http"
	"net/url"
	"strings"
	"time"
)

const TestBaseURL = "https://testapi.suawave.com"

type SimulateDepositParams struct {
	Callback string
	Value    string
}

type SimulatedDeposit struct {
	Status                 string `json:"status"`
	Ticker                 string `json:"ticker"`
	AddressIn              string `json:"address_in"`
	TxidIn                 string `json:"txid_in"`
	ValueCoin              string `json:"value_coin"`
	MinimumTransactionCoin string `json:"minimum_transaction_coin"`
	Forwarded              string `json:"forwarded"`
	Livemode               string `json:"livemode"`
}

type TestDeposit struct {
	TxidIn    string    `json:"txid_in"`
	ValueCoin string    `json:"value_coin"`
	State     string    `json:"state"`
	TxidOut   string    `json:"txid_out,omitempty"`
	SeenAt    time.Time `json:"seen_at"`
}

type TestDeposits struct {
	Status    string        `json:"status"`
	Ticker    string        `json:"ticker"`
	AddressIn string        `json:"address_in"`
	Livemode  string        `json:"livemode"`
	Deposits  []TestDeposit `json:"deposits"`
}

func testHelperPath(ticker, suffix string) (string, error) {
	path, err := tickerPath(ticker, suffix)
	if err != nil {
		return "", err
	}
	return "/test_helpers" + path, nil
}

func (c *Client) SimulateDeposit(ctx context.Context, ticker string, p SimulateDepositParams) (*SimulatedDeposit, error) {
	path, err := testHelperPath(ticker, "deposit")
	if err != nil {
		return nil, err
	}
	if p.Callback == "" {
		return nil, fmt.Errorf("%w: callback is required", ErrInvalidArgument)
	}
	query := url.Values{"callback": {p.Callback}}
	if v := strings.TrimSpace(p.Value); v != "" {
		query.Set("value", v)
	}
	var out SimulatedDeposit
	if _, err := c.do(ctx, request{method: http.MethodPost, path: path, query: query}, &out); err != nil {
		return nil, err
	}
	return &out, nil
}

func (c *Client) TestDeposits(ctx context.Context, ticker, callback string) (*TestDeposits, error) {
	path, err := testHelperPath(ticker, "deposits")
	if err != nil {
		return nil, err
	}
	if callback == "" {
		return nil, fmt.Errorf("%w: callback is required", ErrInvalidArgument)
	}
	var out TestDeposits
	if err := c.publicGet(ctx, path, url.Values{"callback": {callback}}, &out); err != nil {
		return nil, err
	}
	return &out, nil
}
